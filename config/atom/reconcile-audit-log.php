<?php

/*
 * RECONCILE de UNA sola propiedad PROJECT-MANAGED de la tabla `setting`: audit_log_enabled = 1 (opción nativa «Registrar la
 * creación y modificación de descripciones»).
 *
 * Se ejecuta con `php symfony tools:run` desde config/atom/reconcile.sh, dentro del servicio `reconcile`. Toca únicamente esta fila.
 *
 * Por qué: RF-06 / HE2-HU-002 exigen registrar la fecha y el usuario responsable de las modificaciones. AtoM ya lo hace
 * (tabla `audit_log`), pero viene apagado. Se consulta en Administrador → Historial (solo administradores) y en
 * `/{slug}/informationobject/modifications` (el plugin la restringe a quien puede editar la descripción: la acción nativa
 * la deja ver a cualquiera que pueda leer la ficha, incluido el público).
 * Solo se registra lo que se guarde a partir de que el ajuste esté activo: no reconstruye autoría anterior.
 *
 * Mismo procedimiento que reconcile-reference-codes.php: observar (SQL) → validar → escribir con QubitSetting solo si
 * difiere → invalidar SOLO `settings:i18n:*` → exigir la postcondición en BD y caché. Un valor propio en otra cultura que
 * impida satisfacer el estado deseado es STOP antes de cualquier efecto.
 *
 * Exit: 0 éxito; 105 no se pudo observar; 106 la escritura falló; 107 no se pudo invalidar la caché;
 *       108 no reconciliable (override en otra cultura, detectado ANTES de escribir) o postcondición no satisfecha.
 */
(static function (): void {
    $name = 'audit_log_enabled';
    $desired = '1';

    $log = static function (string $message) use ($name): void {
        echo "reconcile: {$name}: {$message}\n";
    };
    $fail = static function (int $code, string $message) use ($log): never {
        $log($message);

        exit($code);
    };

    // Filas i18n del setting (sin scope) con su cultura fuente. Lectura directa: independiente del objeto Propel que se escriba.
    $observe = static function () use ($name): array {
        $rows = QubitPdo::fetchAll(
            'SELECT s.id, s.source_culture, i.culture, i.value FROM setting s LEFT JOIN setting_i18n i ON i.id = s.id '
            .'WHERE s.name = ? AND (s.scope IS NULL OR s.scope = "")',
            [$name]
        );
        $ids = array_unique(array_map(static fn ($r) => $r->id, $rows));
        $source = null;
        $overrides = [];
        foreach ($rows as $r) {
            if (null === $r->culture) {
                continue;
            }
            if ($r->culture === $r->source_culture) {
                $source = (string) $r->value;
            } elseif ('' !== (string) $r->value) {
                $overrides[$r->culture] = (string) $r->value;
            }
        }

        return ['settings' => count($ids), 'source' => $source, 'overrides' => $overrides];
    };

    try {
        $before = $observe();
    } catch (Throwable $e) {
        $fail(105, 'no se pudo observar el estado ('.get_class($e).')');
    }
    if ($before['settings'] > 1) {
        $fail(105, 'existe más de una fila con este nombre; no se toca nada');
    }
    // STOP antes de escribir: un valor propio en otra cultura anularía el 1 y el proyecto no decide qué hacer con él.
    if ([] !== $before['overrides']) {
        $fail(108, 'NO RECONCILIABLE: hay valores propios en otras culturas ('.implode(',', array_keys($before['overrides'])).') que anularían el 1; no se escribe, no se modifican y no se invalida la caché');
    }

    if (1 === $before['settings'] && $desired === $before['source']) {
        $log('ya es 1 en la BD; sin escritura');
    } else {
        try {
            $setting = QubitSetting::getByName($name);
            if (null === $setting) {
                // Como la pantalla de ajustes globales de AtoM, que la crea al guardarla por primera vez.
                $setting = QubitSetting::createNewSetting($name, $desired);
                $log('no existía; creada con valor 1');
            }
            $setting->setValue($desired, ['sourceCulture' => true]);
            $setting->save();
        } catch (Throwable $e) {
            $fail(106, 'la escritura falló ('.get_class($e).')');
        }
        $log('escrito 1 en la BD');
    }

    try {
        QubitCache::getInstance()->removePattern('settings:i18n:*');
    } catch (Throwable $e) {
        $fail(107, 'no se pudo invalidar la caché de settings ('.get_class($e).')');
    }
    $log('caché de settings invalidada (settings:i18n:*)');

    // Postcondición 1: la BD.
    $after = $observe();
    if (1 !== $after['settings'] || $desired !== $after['source']) {
        $fail(108, 'POSTCONDICIÓN NO SATISFECHA: el valor en la BD no es 1');
    }
    if ([] !== $after['overrides']) {
        $fail(108, 'POSTCONDICIÓN NO SATISFECHA: hay valores propios en otras culturas ('.implode(',', array_keys($after['overrides'])).') que anularían el 1; no se tocan');
    }

    // Postcondición 2: lo que una request vería. Valor efectivo recalculado como lo hace QubitSettingsFilter…
    $effective = QubitSetting::getSettingsArray()['app_'.$name] ?? null;
    if ($desired !== (string) $effective) {
        $fail(108, 'POSTCONDICIÓN NO SATISFECHA: el valor efectivo recalculado no es 1');
    }
    // …y ninguna entrada de caché de settings que exista (p. ej. repoblada por un atom en marcha) puede seguir con otro valor.
    $cache = QubitCache::getInstance();
    $cultures = array_unique(array_merge(
        [sfConfig::get('sf_default_culture'), 'en'],
        QubitPdo::fetchAll('SELECT DISTINCT culture FROM setting_i18n', [], ['fetchMode' => PDO::FETCH_COLUMN])
    ));
    foreach ($cultures as $culture) {
        $key = 'settings:i18n:'.$culture;
        if ($cache->has($key)) {
            $cached = unserialize($cache->get($key));
            if ($desired !== (string) ($cached['app_'.$name] ?? '')) {
                $fail(108, "POSTCONDICIÓN NO SATISFECHA: la caché {$key} conserva otro valor");
            }
        }
    }
    $log('OK: BD = 1, valor efectivo = 1, caché de settings sin valores obsoletos');
})();
