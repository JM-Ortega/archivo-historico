#!/usr/bin/env bash
# Regresiones de KAN-173 sobre las reglas de catalogación (productor, registro de modificaciones, fechas, niveles
# inferiores, textos, renombrar, mover y rutas).
#
#   plugins/arUnicaucaB5Plugin/tests/test-cataloging-rules.sh
#
# Ejecuta tests/cataloging-rules.php dentro del servicio `atom` (`php symfony tools:run`): conduce las páginas reales por
# HTTP contra `nginx` con el admin DEV y observa por SQL. Crea sus propios datos y los borra al terminar.
# Requiere el runtime arriba con el reconcile aplicado y el worker en marcha. Credenciales: ATOM_ADMIN_EMAIL / ATOM_ADMIN_PASSWORD.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../../.." && pwd)"
cd "$ROOT"

# Las clases nuevas del plugin (lib/, modules/) entran en el autoload de Symfony tras limpiar su caché.
docker compose exec -T atom php symfony cc >/dev/null

docker compose exec -T \
  -e CATALOGING_TEST_EMAIL="${ATOM_ADMIN_EMAIL:-admin@unicauca.edu.co}" \
  -e CATALOGING_TEST_PASSWORD="${ATOM_ADMIN_PASSWORD:-admin_dev_12345}" \
  atom php symfony tools:run plugins/arUnicaucaB5Plugin/tests/cataloging-rules.php
