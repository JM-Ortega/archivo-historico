#!/usr/bin/env bash
# Prueba de integración del reconcile de `audit_log_enabled = 1` (config/atom/reconcile-audit-log.php) contra el Compose DEV.
#
#   config/atom/tests/test-reconcile-audit-log.sh
#
# Los casos que alteran el setting corren sobre una BD SCRATCH clonada de `atom` (usuario propio con permisos solo sobre ella),
# que se elimina al terminar. La caché de settings (Memcached) es compartida y derivada: la última sección la invalida con un
# reconcile real. Requiere el runtime arriba (`docker compose up -d --wait`).
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../../.." && pwd)"
cd "$ROOT"
COMPOSE=(docker compose)
ROOT_PW="${MYSQL_ROOT_PASSWORD:-my-secret-pw}"
RUN="$(head -c6 /dev/urandom | od -An -tx1 | tr -d ' \n')"
SCRATCH="ra$RUN" # sin "_": en GRANT, "_" de un nombre de base es un comodín
USR="au$RUN"
PW="pw$RUN"
TMP="$(mktemp -d)"
NAME=audit_log_enabled
fails=0
OUT=
RC=0
CREATED_DB=0
CREATED_USER=0

expect() { # <descripción> <esperado> <resultado>
  if [[ "$3" == "$2" ]]; then echo "PASS  $1 -> ${3:0:100}"; else echo "FAIL  $1 -> ${3:0:600} (esperado ${2:0:600})"; fails=$((fails + 1)); fi
}
expect_out() { # <descripción> <regex que debe aparecer en $OUT>
  if grep -Eq "$2" <<<"$OUT"; then echo "PASS  $1"; else echo "FAIL  $1 (no aparece /$2/ en: ${OUT:0:800})"; fails=$((fails + 1)); fi
}

admin() { "${COMPOSE[@]}" exec -T percona mysql --default-character-set=utf8mb4 -uroot -p"$ROOT_PW" --batch --skip-column-names "$@" 2>/dev/null; }
cleanup() {
  ((CREATED_DB)) && admin -e "DROP DATABASE \`$SCRATCH\`" || true
  ((CREATED_USER)) && admin -e "DROP USER '$USR'@'%'" || true
  rm -rf "$TMP"
}
trap cleanup EXIT

rows() { # <db> → "source_culture/culture=valor" por fila i18n del setting
  admin "$1" -e "SELECT CONCAT_WS('/', s.source_culture, CONCAT(i.culture, '=', i.value)) FROM setting s JOIN setting_i18n i ON i.id = s.id WHERE s.name = '$NAME' ORDER BY i.culture" | tr '\n' ' '
}
others() { # <db> → huella de todas las demás filas de settings
  admin "$1" -e "SELECT CONCAT_WS('~', s.id, s.name, IFNULL(s.scope,''), s.source_culture, IFNULL(i.culture,''), IFNULL(i.value,'')) FROM setting s
    LEFT JOIN setting_i18n i ON i.id = s.id WHERE s.name <> '$NAME' ORDER BY s.id, i.culture" | sha256sum | cut -c1-16
}
fp() { admin "$1" -e "CHECKSUM TABLE setting, setting_i18n" | tr -s '\t' ' ' | tr '\n' ';'; }
remove() { admin "$SCRATCH" -e "DELETE i FROM setting_i18n i JOIN setting s ON s.id = i.id WHERE s.name = '$NAME'; DELETE FROM setting WHERE name = '$NAME'"; }
reconcile() { # sobre la BD scratch → $OUT y $RC
  RC=0
  OUT=$("${COMPOSE[@]}" run --rm --no-deps -T \
    -e ATOM_MYSQL_DSN="mysql:host=percona;port=3306;dbname=$SCRATCH;charset=utf8mb4" \
    -e ATOM_MYSQL_USERNAME="$USR" -e ATOM_MYSQL_PASSWORD="$PW" \
    reconcile bash -c 'cd /atom/src && php symfony tools:run /project/scripts/reconcile-audit-log.php' 2>&1) || RC=$?
}

echo "== Contrato estático =="
CFG="$("${COMPOSE[@]}" config --format json)"
expect "reconcile monta el script RO" "True" \
  "$(python3 -c "import json,sys; v=[x for x in json.load(sys.stdin)['services']['reconcile']['volumes'] if x['target']=='/project/scripts/reconcile-audit-log.php']; print(len(v)==1 and v[0].get('read_only') is True)" <<<"$CFG")"
expect "reconcile.sh ejecuta el paso" "1" "$(grep -c 'tools:run "$HERE/reconcile-audit-log.php"' config/atom/reconcile.sh || true)"
expect "el script no usa flush_all" "0" "$(grep -vE '^[[:space:]]*(/?\*|//)' config/atom/reconcile-audit-log.php | grep -ci 'flush' || true)"

echo "== preparación: BD scratch clonada de atom =="
DEV_FP_BEFORE="$(fp atom)"
admin -e "CREATE DATABASE \`$SCRATCH\`"; CREATED_DB=1
admin -e "CREATE USER '$USR'@'%' IDENTIFIED BY '$PW'"; CREATED_USER=1
admin -e "GRANT ALL PRIVILEGES ON \`$SCRATCH\`.* TO '$USR'@'%'"
"${COMPOSE[@]}" exec -T percona sh -c "mysqldump -uroot -p\"\$MYSQL_ROOT_PASSWORD\" atom 2>/dev/null | mysql -uroot -p\"\$MYSQL_ROOT_PASSWORD\" $SCRATCH 2>/dev/null"

echo "== A. Instalación nueva: la fila no existe → se crea con 1 =="
remove
OTHERS0="$(others "$SCRATCH")"
reconcile
expect "exit 0" "0" "$RC"
expect_out "creada" "no existía; creada con valor 1"
expect_out "postcondición" "OK: BD = 1, valor efectivo = 1"
expect "una sola fila con 1" "1" "$(admin "$SCRATCH" -e "SELECT COUNT(*) FROM setting s JOIN setting_i18n i ON i.id = s.id WHERE s.name = '$NAME' AND i.value = '1'")"
expect "el resto de settings intacto" "$OTHERS0" "$(others "$SCRATCH")"

echo "== B. Idempotencia =="
FP1="$(fp "$SCRATCH")"
reconcile
expect "exit 0" "0" "$RC"
expect_out "sin escritura" "ya es 1 en la BD; sin escritura"
expect "tablas de settings idénticas" "$FP1" "$(fp "$SCRATCH")"

echo "== C. Instalación existente apagada: 0 → 1 =="
admin "$SCRATCH" -e "UPDATE setting_i18n i JOIN setting s ON s.id = i.id AND i.culture = s.source_culture SET i.value = '0' WHERE s.name = '$NAME'"
reconcile
expect "exit 0" "0" "$RC"
expect_out "escrito" "escrito 1 en la BD"

echo "== D. Override en otra cultura → STOP (108) antes de escribir =="
admin "$SCRATCH" -e "UPDATE setting_i18n i JOIN setting s ON s.id = i.id AND i.culture = s.source_culture SET i.value = '0' WHERE s.name = '$NAME'"
admin "$SCRATCH" -e "INSERT INTO setting_i18n (id, culture, value) SELECT id, 'fr', '0' FROM setting WHERE name = '$NAME'"
FP2="$(fp "$SCRATCH")"
reconcile
expect "exit 108" "108" "$RC"
expect_out "NO RECONCILIABLE" "NO RECONCILIABLE"
expect "ninguna escritura" "$FP2" "$(fp "$SCRATCH")"

expect "la BD real no cambió durante los casos scratch" "$DEV_FP_BEFORE" "$(fp atom)"

echo "== E. Reconcile real sobre la DEV (invalida la caché compartida) =="
RC=0
"${COMPOSE[@]}" run --rm --no-deps -T reconcile >"$TMP/rec.log" 2>&1 || RC=$?
expect "reconcile completo: termina con exit 0" "0" "$RC"
expect "reconcile completo: paso aplicado y verificado" "1" "$(grep -c 'audit_log_enabled: OK: BD = 1' "$TMP/rec.log" || true)"
FP_DEV="$(fp atom)"
RC=0
"${COMPOSE[@]}" run --rm --no-deps -T reconcile >"$TMP/rec2.log" 2>&1 || RC=$?
expect "reconcile repetido: termina con exit 0" "0" "$RC"
expect "DEV: repetido sin escritura" "1;$FP_DEV" "$(grep -c 'audit_log_enabled: ya es 1 en la BD; sin escritura' "$TMP/rec2.log" || true);$(fp atom)"

echo
if ((fails)); then echo "test-reconcile-audit-log: $fails fallo(s)"; exit 1; fi
echo "test-reconcile-audit-log: OK"
