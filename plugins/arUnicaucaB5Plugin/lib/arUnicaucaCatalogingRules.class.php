<?php

/**
 * Reglas de catalogación que el servidor exige antes de guardar, comunes a las rutas que crean, editan, renombran o mueven
 * descripciones (formulario de catalogación, «Agregar nuevos niveles inferiores», «Renombrar» y «Mover»).
 *
 * Solo comprueban: no corrigen ni normalizan lo escrito (como mucho se ignoran los espacios de los extremos, igual que AtoM
 * con la signatura). Una operación rechazada no guarda nada.
 */
class arUnicaucaCatalogingRules
{
    /** Columnas VARCHAR(1024) de AtoM: signatura, título, fecha textual, identificadores... (caracteres). */
    public const SHORT_MAX = 1024;

    /** Columnas TEXT de MySQL (bytes). Por encima, AtoM responde HTTP 500. */
    public const TEXT_MAX_BYTES = 65535;

    /** Campos de la ficha que AtoM guarda en una columna de 1024 caracteres => nombre que ve el catalogador. */
    private const SHORT_FIELDS = [
        'identifier' => 'La signatura o el identificador',
        'title' => 'El título',
        'descriptionIdentifier' => 'El identificador de la descripción',
        'institutionResponsibleIdentifier' => 'El identificador de la institución responsable',
    ];

    /** Vacío o formado solo por espacios, separadores, controles o caracteres de formato invisibles (p. ej. U+200B). */
    public static function isBlank(string $value): bool
    {
        return 1 === preg_match('/^[\s\p{Z}\p{Cc}\p{Cf}]*\z/u', $value);
    }

    /** Escrito, pero sin ningún carácter visible. Los espacios comunes los trata ya la regla de campo obligatorio. */
    public static function isInvisibleOnly(string $value): bool
    {
        return '' !== trim($value) && self::isBlank($value);
    }

    public static function isTooLong(string $value): bool
    {
        return mb_strlen($value, 'UTF-8') > self::SHORT_MAX;
    }

    /**
     * Fecha normalizada (Desde / Hasta): AAAA, AAAA-MM o AAAA-MM-DD, y las formas compactas AAAAMMDD y AAAAMM que AtoM ya
     * convierte. «00» en el mes o el día es la notación parcial nativa. No se interpreta ningún otro formato.
     *
     * @return null|int[] [año, mes, día], con 0 en lo que no se indica; null si no es una fecha válida
     */
    public static function dateParts(string $value): ?array
    {
        if (!preg_match('/^(\d{4})(?:-(\d{2})(?:-(\d{2}))?)?\z/', $value, $m) && !preg_match('/^(\d{4})(\d{2})(\d{2})?\z/', $value, $m)) {
            return null;
        }
        [$year, $month, $day] = [(int) $m[1], (int) ($m[2] ?? 0), (int) ($m[3] ?? 0)];
        if (0 === $year || $month > 12 || (0 === $month && 0 !== $day)) {
            return null;
        }
        if (0 !== $day && !checkdate($month, $day, $year)) {
            return null;
        }

        return [$year, $month, $day];
    }

    /** «Hasta» termina antes de que empiece «Desde». Con fechas parciales solo si no hay forma de que el rango sea válido. */
    public static function isInvertedRange(array $start, array $end): bool
    {
        return [$start[0], $start[1], $start[2]] > [$end[0], $end[1] ?: 12, $end[2] ?: 31];
    }

    /**
     * Errores de las columnas Desde / Hasta de una fila de fecha.
     *
     * @param array $row    campos enviados: startDate, endDate
     * @param array $stored valores que la fila ya tenía, tal como se pintan; reenviarlos sin cambios nunca bloquea el guardado
     *
     * @return string[]
     */
    public static function dateRowErrors(array $row, array $stored = []): array
    {
        $errors = $parts = [];
        $unchanged = true;
        foreach (['startDate' => 'Desde', 'endDate' => 'Hasta'] as $field => $label) {
            $value = self::text($row, $field);
            $same = array_key_exists($field, $stored) && $value === trim((string) $stored[$field]);
            $unchanged = $unchanged && $same;
            if ('' === $value) {
                continue;
            }
            if (null === $parts[$field] = self::dateParts($value)) {
                if (!$same) {
                    $errors[] = "«{$value}» no es una fecha válida en «{$label}». Usa AAAA, AAAA-MM o AAAA-MM-DD, o déjalo vacío y escribe la fecha como está registrada en «Fecha o período registrado».";
                }
            }
        }

        if (!$unchanged && isset($parts['startDate'], $parts['endDate']) && self::isInvertedRange($parts['startDate'], $parts['endDate'])) {
            $errors[] = '«Hasta» ('.self::text($row, 'endDate').') es anterior a «Desde» ('.self::text($row, 'startDate').'). Revisa el rango.';
        }

        return $errors;
    }

    /**
     * Textos que no caben en la base de datos y signaturas o títulos sin caracteres visibles.
     *
     * @param array $post    POST del formulario de catalogación
     * @param bool  $isUnit  en la unidad documental el título enviado se ignora (es la signatura)
     *
     * @return array ['fields' => [campo => mensaje], 'global' => [mensaje]]
     */
    public static function textErrors(array $post, bool $isUnit): array
    {
        $fields = $global = [];

        foreach (['identifier' => 'La signatura o el identificador no puede estar formado solo por caracteres invisibles.', 'title' => 'El título no puede estar formado solo por caracteres invisibles.'] as $name => $message) {
            if (('title' !== $name || !$isUnit) && self::isInvisibleOnly(self::raw($post, $name))) {
                $fields[$name] = $message;
            }
        }

        // KAN-164: en la unidad documental los Folios nunca son solo caracteres invisibles (valdría como vacío y se guardaría).
        if ($isUnit && self::isInvisibleOnly(self::raw($post, 'extentAndMedium'))) {
            $fields['extentAndMedium'] = 'Los folios no pueden estar formados solo por caracteres invisibles.';
        }

        foreach (self::SHORT_FIELDS as $name => $label) {
            if (('title' !== $name || !$isUnit) && self::isTooLong(self::text($post, $name))) {
                $fields[$name] = "{$label} admite como máximo ".self::SHORT_MAX.' caracteres.';
            }
        }

        foreach (self::rows($post, 'alternativeIdentifiers') as $row) {
            if (self::isTooLong(self::raw($row, 'label'))) {
                $global[] = 'La etiqueta de un identificador alternativo admite como máximo '.self::SHORT_MAX.' caracteres.';
            }
        }

        foreach ($post as $name => $value) {
            $tooBig = false;
            $items = [$value];
            array_walk_recursive($items, static function ($item) use (&$tooBig): void {
                $tooBig = $tooBig || (is_string($item) && strlen($item) > self::TEXT_MAX_BYTES);
            });
            if (!$tooBig) {
                continue;
            }
            $message = 'Este texto es demasiado largo para guardarse. El máximo ronda los 65.000 caracteres.';
            if (is_string($value)) {
                $fields[$name] = $message;
            } else {
                $global[] = 'Uno de los textos de las tablas (notas, fechas o identificadores) es demasiado largo. El máximo ronda los 65.000 caracteres.';
            }
        }

        return ['fields' => $fields, 'global' => array_values(array_unique($global))];
    }

    /**
     * «Agregar nuevos niveles inferiores»: cada fila escrita crea una descripción, así que cumple las mismas reglas que un
     * alta desde el formulario.
     *
     * @param array          $rows             filas enviadas (identifier, levelOfDescription = id del término, title, date...)
     * @param null|QubitTerm $parentLevel      nivel con el que queda la ficha que se está guardando
     * @param string         $parentIdentifier signatura enviada para esa ficha (para no repetirla en una unidad hija)
     * @param int            $parentId         id de la ficha (0 en un alta)
     *
     * @return string[]
     */
    public static function childRowErrors(array $rows, ?QubitTerm $parentLevel, string $parentIdentifier, int $parentId): array
    {
        $errors = $seen = [];
        if (arUnicaucaCatalogingLevels::PROFILE_UNIT === arUnicaucaCatalogingLevels::profile($parentLevel) && '' !== $parentIdentifier) {
            $seen[] = $parentIdentifier;
        }
        $levels = [];
        foreach (arUnicaucaCatalogingLevels::visibleTerms(QubitTerm::getLevelsOfDescription()) as $term) {
            $levels[(string) $term->id] = $term;
        }

        $number = 0;
        foreach ($rows as $row) {
            ++$number;
            if (!is_array($row) || !self::isChildRowUsed($row)) {
                continue;
            }
            $prefix = "Nuevos niveles inferiores, fila {$number}: ";
            $identifier = self::text($row, 'identifier');
            $title = self::text($row, 'title');
            $levelId = self::text($row, 'levelOfDescription');
            $level = $levels[$levelId] ?? null;

            if ('' !== $levelId && null === $level) {
                $errors[] = $prefix.'elige un nivel de la lista.';

                continue;
            }
            if (self::isInvisibleOnly($identifier) || self::isInvisibleOnly($title)) {
                $errors[] = $prefix.'la signatura y el título no pueden estar formados solo por caracteres invisibles.';

                continue;
            }
            $extent = self::text($row, 'extentAndMedium');
            foreach ([$identifier, $title, self::text($row, 'date')] as $value) {
                if (self::isTooLong($value)) {
                    $errors[] = $prefix.'la signatura, el título y la fecha admiten como máximo '.self::SHORT_MAX.' caracteres.';

                    break;
                }
            }

            // Folios (columna TEXT, como en el formulario principal): solo el límite de bytes de AtoM.
            if (strlen(self::raw($row, 'extentAndMedium')) > self::TEXT_MAX_BYTES) {
                $errors[] = $prefix.'los folios son demasiado largos para guardarse. El máximo ronda los 65.000 caracteres.';
            }

            $profile = arUnicaucaCatalogingLevels::profile($level);
            if (arUnicaucaCatalogingLevels::PROFILE_GROUPING === $profile) {
                if (self::isBlank($identifier) && self::isBlank($title)) {
                    $errors[] = $prefix.'escribe el título de la descripción (o su signatura).';
                }
            } elseif (self::isBlank($identifier)) {
                $errors[] = $prefix.(arUnicaucaCatalogingLevels::PROFILE_UNIT === $profile ? 'escribe la signatura de la unidad documental.' : 'escribe el identificador de la descripción.');
            } elseif (arUnicaucaCatalogingLevels::PROFILE_UNIT === $profile) {
                $repeated = self::isSignatureTaken($identifier, 0, $parentId);
                foreach ($seen as $other) {
                    $repeated = $repeated || self::sameSignature($identifier, $other);
                }
                if ($repeated) {
                    $errors[] = $prefix."la signatura «{$identifier}» ya está asignada a otra unidad documental.";
                }
                $seen[] = $identifier;
            }
            // KAN-164: crear una unidad documental exige Folios, también desde «Agregar nuevos niveles inferiores». Las
            // agrupaciones (y las descripciones sin nivel) no lo exigen.
            if (arUnicaucaCatalogingLevels::PROFILE_UNIT === $profile) {
                if (self::isInvisibleOnly(self::raw($row, 'extentAndMedium'))) {
                    $errors[] = $prefix.'los folios no pueden estar formados solo por caracteres invisibles.';
                } elseif (self::isBlank($extent)) {
                    $errors[] = $prefix.'escribe los folios de la unidad documental.';
                }
            }

            if (!self::isAllowedUnder($level, $parentLevel)) {
                $errors[] = $prefix.'un(a) «'.$level.'» no puede quedar dentro de esta descripción según su nivel.';
            }

            foreach (self::dateRowErrors($row) as $message) {
                $errors[] = $prefix.$message;
            }
        }

        return $errors;
    }

    /** La fila de niveles inferiores tiene algo escrito (la fila vacía final de la tabla no cuenta). */
    public static function isChildRowUsed(array $row): bool
    {
        foreach (['identifier', 'levelOfDescription', 'title', 'extentAndMedium', 'date', 'startDate', 'endDate'] as $field) {
            if ('' !== trim(self::raw($row, $field))) {
                return true;
            }
        }

        return false;
    }

    /** Una descripción de nivel $level admite como padre directo una de nivel $parentLevel (misma regla que en el alta). */
    public static function isAllowedUnder(?QubitTerm $level, ?QubitTerm $parentLevel): bool
    {
        $allowed = arUnicaucaCatalogingLevels::allowedParentLevels(arUnicaucaCatalogingLevels::hierarchyPosition($level));
        if ($allowed >= 4) {
            return true;
        }
        $position = arUnicaucaCatalogingLevels::hierarchyPosition($parentLevel);

        return null !== $position && $position < $allowed;
    }

    /** $resource puede quedar directamente dentro de $parent (el nivel superior siempre se admite). */
    public static function canMoveUnder(QubitInformationObject $resource, QubitInformationObject $parent): bool
    {
        return QubitInformationObject::ROOT_ID == $parent->id
            || self::isAllowedUnder($resource->levelOfDescription, $parent->levelOfDescription);
    }

    /** La signatura ya la tiene otra unidad documental (simple o compuesta) distinta de las excluidas. */
    public static function isSignatureTaken(string $identifier, int $excludeId, int $alsoExcludeId = 0): bool
    {
        $unitLevelIds = [];
        foreach (QubitTerm::getLevelsOfDescription() as $term) {
            if (arUnicaucaCatalogingLevels::PROFILE_UNIT === arUnicaucaCatalogingLevels::profile($term)) {
                $unitLevelIds[] = (int) $term->id;
            }
        }
        if ([] === $unitLevelIds) {
            return false;
        }

        $placeholders = implode(',', array_fill(0, count($unitLevelIds), '?'));

        return 0 < (int) QubitPdo::fetchColumn(
            "SELECT COUNT(*) FROM information_object
             WHERE identifier = ? AND level_of_description_id IN ({$placeholders}) AND id NOT IN (?, ?)",
            array_merge([$identifier], $unitLevelIds, [$excludeId, $alsoExcludeId])
        );
    }

    /**
     * Dos signaturas son la misma con la collation efectiva de `information_object.identifier` (la misma con la que
     * isSignatureTaken() consulta la BD), para que dentro de un mismo envío y contra la BD se decida igual.
     */
    public static function sameSignature(string $a, string $b): bool
    {
        static $collation = null;
        if (null === $collation) {
            $name = QubitPdo::fetchColumn(
                "SELECT COLLATION_NAME FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'information_object' AND COLUMN_NAME = 'identifier'"
            );
            $collation = is_string($name) && preg_match('/^[a-z0-9_]+$/', $name) ? $name : '';
        }
        if ('' === $collation) {
            return mb_strtolower($a) === mb_strtolower($b);
        }

        return 1 === (int) QubitPdo::fetchColumn(
            "SELECT CONVERT(? USING utf8mb4) COLLATE {$collation} = CONVERT(? USING utf8mb4) COLLATE {$collation}",
            [$a, $b]
        );
    }

    private static function raw(array $row, string $field): string
    {
        return isset($row[$field]) && is_string($row[$field]) ? $row[$field] : '';
    }

    private static function text(array $row, string $field): string
    {
        return trim(self::raw($row, $field));
    }

    private static function rows(array $post, string $name): array
    {
        return isset($post[$name]) && is_array($post[$name]) ? array_filter($post[$name], 'is_array') : [];
    }
}
