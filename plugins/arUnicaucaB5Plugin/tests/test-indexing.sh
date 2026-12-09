#!/usr/bin/env bash
# Prueba de la política de indexación y del sitemap dinámico.
#
#   plugins/arUnicaucaB5Plugin/tests/test-indexing.sh                       # solo lectura
#   INDEXING_TEST_MUTATE=1 plugins/arUnicaucaB5Plugin/tests/test-indexing.sh # además publica/despublica una descripción
#
# 1) Casos unitarios (PHP del servicio `atom`, sin base de datos): decisión canonical/noindex, dominio base y caché del sitemap.
# 2) Peticiones HTTP anónimas a `nginx` (solo lectura): sitemap (XML válido, sin duplicados, sin `index.php`, sin `/home`, con
#    las tres páginas estáticas y todas las descripciones publicadas), canonical y noindex en páginas operativas y de
#    autenticación (incluido el login que AtoM muestra con 200 en rutas protegidas).
# 3) Solo con INDEXING_TEST_MUTATE=1 y contra un entorno LOCAL de ensayo: despublica una descripción, comprueba que sale del
#    sitemap al regenerar la caché y la deja exactamente como estaba (estado y `updated_at`; trap incluso si algo falla). Nunca se
#    ejecuta contra una URL que no sea de esta máquina.
# Requiere el runtime arriba (`docker compose up -d --wait`) con descripciones cargadas. Variables: BASE (por defecto
# http://localhost:8080), COMPOSE_PROJECT_NAME (para otro entorno), INDEXING_SLUG (descripción de prueba publicada).
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../../.." && pwd)"
cd "$ROOT"
BASE="${BASE:-http://localhost:8080}"
MUTATE="${INDEXING_TEST_MUTATE:-0}"
fail=0
ok()   { echo "  ok   $1"; }
bad()  { echo "  FAIL $1"; fail=1; }
check(){ if [ "$2" = "$3" ]; then ok "$1"; else bad "$1 -> esperado «$2», obtenido «$3»"; fi; }
atom() { docker compose exec -T atom "$@"; }
fixture() { docker compose exec -T -e INDEXING_MODE="$1" -e INDEXING_SLUG="${2:-}" -e INDEXING_STATUS="${3:-}" -e INDEXING_TEST_MUTATE="$MUTATE" atom php symfony tools:run plugins/arUnicaucaB5Plugin/tests/indexing-fixture.php | tail -n 1 | tr -d '\r'; }
http_code() { curl -s -o /dev/null -w '%{http_code}' "$1"; }
head_tags() { curl -s "$1" | grep -oE '<link rel="canonical" href="[^"]*">|<meta name="robots" content="[^"]*">' | tr '\n' ' ' | sed 's/ $//'; }
cache_files() { atom sh -c 'ls cache/arUnicaucaSitemap-*.xml 2>/dev/null | wc -l' | tr -d '\r '; }
clear_sitemap_cache() { atom sh -c 'rm -f cache/arUnicaucaSitemap-*'; }

# Host de BASE (sin esquema, credenciales, puerto ni ruta; los corchetes del IPv6 se conservan).
base_host() {
  local a="${1#*://}"; a="${a%%[/?#]*}"; a="${a##*@}"
  if [[ "$a" == \[*\]* ]]; then printf '%s' "${a%%\]*}]"; else printf '%s' "${a%%:*}"; fi
}
# Puerto de BASE ("" si no tiene); falla si no es numérico.
base_port_ok() {
  local a="${1#*://}"; a="${a%%[/?#]*}"; a="${a##*@}"; local rest
  if [[ "$a" == \[*\]* ]]; then rest="${a#*\]}"; else rest="${a#"${a%%:*}"}"; fi
  [[ -z "$rest" || "$rest" =~ ^:[0-9]{1,5}$ ]]
}
is_local_host() {
  local h="$1" o
  case "$h" in
    localhost|'[::1]'|*.localhost) [[ "$h" != .localhost ]]; return ;;
  esac
  if [[ "$h" =~ ^127\.([0-9]{1,3})\.([0-9]{1,3})\.([0-9]{1,3})$ ]]; then
    for o in "${BASH_REMATCH[@]:1}"; do [ "$o" -le 255 ] || return 1; done
    return 0
  fi
  return 1
}

# Con INDEXING_TEST_MUTATE=1 solo se admite un entorno local: nunca una URL remota.
if [ "$MUTATE" = "1" ]; then
  if ! is_local_host "$(base_host "$BASE")" || ! base_port_ok "$BASE"; then
    echo "INDEXING_TEST_MUTATE=1 solo se permite contra un entorno local (BASE=$BASE)"; exit 2
  fi
fi

atom php symfony cc >/dev/null
echo "Unitarias"
atom php plugins/arUnicaucaB5Plugin/tests/indexing-policy.php | grep -E 'FAIL|^OK|FALLARON' || true
atom php plugins/arUnicaucaB5Plugin/tests/indexing-policy.php >/dev/null || fail=1

clear_sitemap_cache
SLUG="$(fixture sample "${INDEXING_SLUG:-}")"
[ -n "$SLUG" ] || { echo "No hay descripciones publicadas con las que probar"; exit 1; }
ORIGINAL="$(fixture state "$SLUG")"            # «<statusId> <updated_at>» antes de empezar
case "$ORIGINAL" in 160\ *) ;; *) echo "$SLUG no está publicada ($ORIGINAL): se necesita una descripción publicada"; exit 1;; esac

tmp="$(mktemp)"; mutated=0
restore() {
  rm -f "$tmp"
  if [ "$mutated" = "1" ]; then
    fixture restore "$SLUG" "${ORIGINAL%% *}" >/dev/null 2>&1 || echo "  AVISO: no se pudo restaurar $SLUG; estado original: $ORIGINAL"
    clear_sitemap_cache || true
  fi
}
trap restore EXIT

echo "Sitemap"
headers="$(curl -s -D - -o "$tmp" "$BASE/sitemap.xml")"
check 'HTTP 200' 200 "$(printf '%s' "$headers" | head -1 | awk '{print $2}')"
check 'Content-Type XML' 'application/xml; charset=utf-8' "$(printf '%s' "$headers" | grep -i '^content-type:' | cut -d' ' -f2- | tr -d '\r')"
check 'Cache-Control sin caché compartida (lleva cookies de sesión)' 'private, no-store' "$(printf '%s' "$headers" | grep -i '^cache-control:' | cut -d' ' -f2- | tr -d '\r')"
check '/index.php/sitemap.xml también responde' 200 "$(http_code "$BASE/index.php/sitemap.xml")"
counts="$(fixture counts)"; published="${counts#published=}"; published="${published%% *}"; static="${counts##*static=}"
check 'hay exactamente tres páginas estáticas públicas' 3 "$static"
report="$(atom php -r '
$d = new DOMDocument(); $d->load("php://stdin");
$locs = []; foreach ($d->getElementsByTagName("loc") as $n) { $locs[] = $n->nodeValue; }
echo "urls=", count($locs), " unicas=", count(array_unique($locs)), " index_php=", count(array_filter($locs, fn ($l) => str_contains($l, "index.php"))), " home=", count(array_filter($locs, fn ($l) => preg_match("#/home$#", $l))), " raiz=", count(array_filter($locs, fn ($l) => preg_match("#^https?://[^/]+/$#", $l))), "\n";' < "$tmp")"
check 'XML bien formado, URL únicas, sin index.php, sin /home y con la portada como /' "urls=$((published + static)) unicas=$((published + static)) index_php=0 home=0 raiz=1" "$report"
BASEURL="$(grep -oE '<loc>https?://[^/<]+/</loc>' "$tmp" | head -1 | sed -E 's#<loc>(.*)/</loc>#\1#')"
check 'el dominio base responde (esquema, host y puerto del propio entorno)' 200 "$(http_code "$BASEURL/")"
for p in about privacy; do check "incluye /$p" 1 "$(grep -c "<loc>$BASEURL/$p</loc>" "$tmp")"; done
check 'no incluye autoridades (los actores responden 404)' 0 "$(grep -cE '<loc>[^<]*(/actor/|/repository/)' "$tmp")"
check "la descripción de prueba ($SLUG) está" 1 "$(grep -c "<loc>$BASEURL/$SLUG</loc>" "$tmp")"

echo "Canonical y noindex (anónimo)"
check 'portada' "<link rel=\"canonical\" href=\"$BASEURL/\">" "$(head_tags "$BASE/")"
check '/home es la portada' "<link rel=\"canonical\" href=\"$BASEURL/\">" "$(head_tags "$BASE/home")"
check 'Acerca de' "<link rel=\"canonical\" href=\"$BASEURL/about\">" "$(head_tags "$BASE/index.php/about")"
want="<link rel=\"canonical\" href=\"$BASEURL/$SLUG\">"
check 'descripción /slug' "$want" "$(head_tags "$BASE/$SLUG")"
check 'descripción /index.php/slug' "$want" "$(head_tags "$BASE/index.php/$SLUG")"
check 'formato alterno ;isad' "$want" "$(head_tags "$BASE/index.php/$SLUG;isad")"
check 'formato alterno ;dc' "$want" "$(head_tags "$BASE/index.php/$SLUG;dc")"
check 'con parámetros de cultura' "$want" "$(head_tags "$BASE/index.php/$SLUG?sf_culture=en")"
noindex='<meta name="robots" content="noindex">'
for p in user/login settings/global search/descriptionUpdates clipboard/view informationobject/browse 'informationobject/browse?sq0=cabildo' 'taxonomy/index?id=42' jobs/browse "$SLUG/edit" "$SLUG/informationobject/modifications" 'no-existe-esta-ficha'; do
  check "noindex en /$p" "$noindex" "$(head_tags "$BASE/index.php/$p")"
done
check 'el login con respuesta 200 en una ruta protegida' 200 "$(http_code "$BASE/index.php/settings/global")"

if [ "$MUTATE" = "1" ]; then
  echo "Publicación y despublicación de $SLUG (entorno de ensayo; estado original: $ORIGINAL)"
  check 'publicada: acceso anónimo' 200 "$(http_code "$BASE/$SLUG")"
  mutated=1
  fixture unpublish "$SLUG" >/dev/null
  check 'borrador: acceso anónimo' 403 "$(http_code "$BASE/$SLUG")"
  check 'borrador: sin canonical y con noindex' "$noindex" "$(head_tags "$BASE/index.php/$SLUG")"
  check 'dentro del TTL el servidor puede seguir sirviendo la copia anterior (caché interna de una hora)' 1 "$(curl -s "$BASE/sitemap.xml" | grep -c "<loc>$BASEURL/$SLUG</loc>")"
  clear_sitemap_cache
  check 'sin archivo de caché' 0 "$(cache_files)"
  check 'tras limpiar la caché el borrador sale del sitemap' 0 "$(curl -s "$BASE/sitemap.xml" | grep -c "<loc>$BASEURL/$SLUG</loc>")"
  check 'y el resto sigue (total - 1)' "$((published + static - 1))" "$(curl -s "$BASE/sitemap.xml" | grep -c '<url>')"
  fixture restore "$SLUG" "${ORIGINAL%% *}" >/dev/null
  mutated=0
  check 'restaurada: estado y updated_at idénticos a los originales' "$ORIGINAL" "$(fixture state "$SLUG")"
  check 'restaurada: acceso anónimo' 200 "$(http_code "$BASE/$SLUG")"
  check 'restaurada: canonical de nuevo' "$want" "$(head_tags "$BASE/index.php/$SLUG")"
  clear_sitemap_cache
  check 'tras limpiar la caché vuelve al sitemap' "$((published + static))" "$(curl -s "$BASE/sitemap.xml" | grep -c '<url>')"
else
  echo "Publicación y despublicación: omitida (solo en un entorno local de ensayo con INDEXING_TEST_MUTATE=1)"
  check 'el modo que modifica datos se rechaza sin INDEXING_TEST_MUTATE=1' 'Modo publish rechazado' "$(docker compose exec -T -e INDEXING_MODE=publish -e INDEXING_SLUG="$SLUG" atom php symfony tools:run plugins/arUnicaucaB5Plugin/tests/indexing-fixture.php 2>&1 | grep -oE 'Modo publish rechazado' | head -1)"
fi

echo "Caché y symfony cc"
curl -s -o /dev/null "$BASE/sitemap.xml"
check 'hay un archivo de caché' 1 "$(cache_files)"
atom php symfony cc >/dev/null
check 'symfony cc elimina la caché del sitemap' 0 "$(cache_files)"
check 'tras symfony cc se regenera sola' "$((published + static))" "$(curl -s "$BASE/sitemap.xml" | grep -c '<url>')"
check 'y vuelve a haber un archivo de caché' 1 "$(cache_files)"

[ "$fail" -eq 0 ] && echo "OK" || { echo "FALLARON pruebas"; exit 1; }
