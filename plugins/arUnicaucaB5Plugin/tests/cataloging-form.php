<?php

/*
 * Prueba de integración del formulario de catalogación (sfIsadPlugin/edit con el override de arUnicaucaB5Plugin).
 *
 * La lanza tests/test-cataloging-form.sh dentro del servicio `atom` con `php symfony tools:run`. Conduce el formulario REAL
 * por HTTP (login de admin, GET del formulario, POST) y serializa el <form id="editForm"> como un navegador sin JavaScript:
 * los selects múltiples envían sus opciones seleccionadas con el mismo nombre (`remitentes[]`, ...) que las entradas ocultas
 * que crea el autocomplete. Toda la observación es SQL directo (QubitPdo), independiente del código bajo prueba.
 *
 * Los actores y lugares de prueba se crean con el modelo (lo que el autocomplete encontraría ya existente). El alta de un
 * nombre nuevo desde el autocomplete (iframe de actor/add) es JavaScript y no se cubre aquí.
 *
 * Todo lo que crea (descripciones, actores, términos) se borra al terminar, también si falla. Exit: 0 todo PASS; 1 algún FAIL.
 *
 * Entorno: CATALOGING_TEST_URL (por defecto http://nginx), CATALOGING_TEST_EMAIL, CATALOGING_TEST_PASSWORD.
 */
(static function (): void {
    $base = rtrim(getenv('CATALOGING_TEST_URL') ?: 'http://nginx', '/');
    $email = getenv('CATALOGING_TEST_EMAIL') ?: 'admin@unicauca.edu.co';
    $password = getenv('CATALOGING_TEST_PASSWORD') ?: 'admin_dev_12345';
    $run = bin2hex(random_bytes(4));
    $fails = 0;
    $created = ['io' => [], 'actor' => [], 'term' => []];

    sfContext::getInstance()->getUser()->setCulture('es');

    $check = static function (string $label, $expected, $actual) use (&$fails): void {
        if ($expected === $actual) {
            echo 'PASS  '.$label."\n";
        } else {
            ++$fails;
            echo 'FAIL  '.$label."\n      esperado: ".json_encode($expected, JSON_UNESCAPED_UNICODE)
                ."\n      obtenido: ".json_encode($actual, JSON_UNESCAPED_UNICODE)."\n";
        }
    };
    $q = static fn (string $sql, array $params = []) => QubitPdo::fetchAll($sql, $params, ['fetchMode' => PDO::FETCH_ASSOC]);
    $col = static fn (string $sql, array $params = []) => QubitPdo::fetchAll($sql, $params, ['fetchMode' => PDO::FETCH_COLUMN]);
    $one = static fn (string $sql, array $params = []) => QubitPdo::fetchColumn($sql, $params);

    // --- HTTP ---------------------------------------------------------------------------------------------------------
    // Un único handle: su motor de cookies mantiene la sesión entre peticiones.
    $curl = curl_init();
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_COOKIEFILE => '',
        CURLOPT_TIMEOUT => 120,
    ]);
    $request = static function (string $path, ?string $body = null) use ($base, $curl): array {
        curl_setopt($curl, CURLOPT_URL, $base.$path);
        if (null === $body) {
            curl_setopt($curl, CURLOPT_HTTPGET, true);
        } else {
            curl_setopt($curl, CURLOPT_POST, true);
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($curl);
        if (false === $raw) {
            throw new RuntimeException('HTTP '.$path.': '.curl_error($curl));
        }
        $size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
        $headers = substr($raw, 0, $size);
        $location = preg_match('/^Location:\s*(\S+)/mi', $headers, $m) ? $m[1] : null;

        return ['code' => curl_getinfo($curl, CURLINFO_HTTP_CODE), 'body' => substr($raw, $size), 'location' => $location];
    };
    $encode = static fn (array $pairs) => implode('&', array_map(static fn ($p) => rawurlencode($p[0]).'='.rawurlencode($p[1]), $pairs));

    // Pares [nombre, valor] que un navegador enviaría desde el formulario (sin JavaScript), en orden de documento.
    $serialize = static function (string $html, string $formId = 'editForm'): array {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();
        $form = (new DOMXPath($dom))->query("//form[@id='{$formId}']")->item(0);
        if (null === $form) {
            throw new RuntimeException("no hay form#{$formId}");
        }
        $pairs = [];
        foreach ((new DOMXPath($dom))->query('.//input|.//textarea|.//select', $form) as $el) {
            $name = $el->getAttribute('name');
            if ('' === $name || $el->hasAttribute('disabled')) {
                continue;
            }
            switch ($el->nodeName) {
                case 'input':
                    $type = strtolower($el->getAttribute('type') ?: 'text');
                    if (in_array($type, ['submit', 'button', 'reset', 'image', 'file'], true)) {
                        break;
                    }
                    if (in_array($type, ['checkbox', 'radio'], true)) {
                        if ($el->hasAttribute('checked')) {
                            $pairs[] = [$name, $el->hasAttribute('value') ? $el->getAttribute('value') : 'on'];
                        }

                        break;
                    }
                    $pairs[] = [$name, $el->getAttribute('value')];

                    break;

                case 'textarea':
                    $pairs[] = [$name, preg_replace('/^\r?\n/', '', $el->textContent)];

                    break;

                case 'select':
                    $options = (new DOMXPath($dom))->query('.//option', $el);
                    $selected = [];
                    foreach ($options as $o) {
                        if ($o->hasAttribute('selected')) {
                            $selected[] = $o->getAttribute('value');
                        }
                    }
                    if ($el->hasAttribute('multiple')) {
                        foreach ($selected as $v) {
                            $pairs[] = [$name, $v];
                        }
                    } elseif ([] !== $selected) {
                        $pairs[] = [$name, end($selected)];
                    } elseif (0 < $options->length) {
                        $pairs[] = [$name, $options->item(0)->getAttribute('value')];
                    }

                    break;
            }
        }

        return $pairs;
    };
    $set = static function (array $pairs, string $name, array $values): array {
        $pairs = array_values(array_filter($pairs, static fn ($p) => $p[0] !== $name));
        foreach ($values as $v) {
            $pairs[] = [$name, $v];
        }

        return $pairs;
    };
    $get = static function (array $pairs, string $name): array {
        return array_values(array_map(static fn ($p) => $p[1], array_filter($pairs, static fn ($p) => $p[0] === $name)));
    };
    // Guarda el formulario y devuelve el id de la descripción (la action redirige a su slug cuando el POST es válido).
    $save = static function (string $path, array $pairs) use ($request, $encode, $one): array {
        $r = $request($path, $encode($pairs));
        $id = null;
        if (302 === $r['code'] && null !== $r['location']) {
            $slug = basename(parse_url($r['location'], PHP_URL_PATH));
            $id = (int) $one('SELECT object_id FROM slug WHERE slug = ?', [$slug]) ?: null;
        }

        return ['id' => $id] + $r;
    };
    $url = static fn (QubitObject $o) => '/index.php/'.$o->slug;
    $editPath = static fn (int $id) => '/index.php/'.$one('SELECT slug FROM slug WHERE object_id = ?', [$id]).'/edit';

    $addProducer = static function (int $io, QubitActor $actor): void {
        $producer = new QubitEvent();
        $producer->objectId = $io;
        $producer->typeId = QubitTerm::CREATION_ID;
        $producer->actorId = $actor->id;
        $producer->indexOnSave = false;
        $producer->save();
    };

    // --- observación ----------------------------------------------------------------------------------------------------
    $roleTypeId = static fn (string $code) => (int) $one(
        'SELECT id FROM term WHERE taxonomy_id = ? AND code = ? COLLATE utf8mb4_bin',
        [QubitTaxonomy::EVENT_TYPE_ID, $code]
    );
    $remitenteId = $roleTypeId('archivo-historico:remitente');
    $destinatarioId = $roleTypeId('archivo-historico:destinatario');
    $seccionId = (int) $one('SELECT id FROM term WHERE taxonomy_id = ? AND code = ? COLLATE utf8mb4_bin', [QubitTaxonomy::LEVEL_OF_DESCRIPTION_ID, 'archivo-historico:seccion']);
    // Actores enlazados por eventos de ese tipo, en orden de alta.
    $roleActors = static fn (int $io, int $type) => array_map('intval', $col('SELECT actor_id FROM event WHERE object_id = ? AND type_id = ? ORDER BY id', [$io, $type]));
    $roleDated = static fn (int $io) => (int) $one(
        'SELECT COUNT(*) FROM event e LEFT JOIN event_i18n i ON i.id = e.id WHERE e.object_id = ? AND e.type_id IN (?, ?)
           AND (e.start_date IS NOT NULL OR e.end_date IS NOT NULL OR i.date IS NOT NULL)',
        [$io, $remitenteId, $destinatarioId]
    );
    $i18n = static fn (int $io, string $column) => $one("SELECT {$column} FROM information_object_i18n WHERE id = ? AND culture = 'es'", [$io]);
    // Huella de todo lo que pertenece a la descripción, menos las columnas indicadas de information_object_i18n.
    $snapshot = static function (int $io, array $skip = []) use ($q): array {
        $i18n = $q('SELECT * FROM information_object_i18n WHERE id = ? ORDER BY culture', [$io]);
        foreach ($i18n as &$row) {
            foreach ($skip as $c) {
                unset($row[$c]);
            }
        }
        unset($row);

        return [
            'information_object' => $q('SELECT * FROM information_object WHERE id = ?', [$io]),
            'information_object_i18n' => $i18n,
            'event' => $q('SELECT e.*, i.culture, i.name, i.description, i.date FROM event e LEFT JOIN event_i18n i ON i.id = e.id WHERE e.object_id = ? ORDER BY e.id, i.culture', [$io]),
            'note' => $q('SELECT n.id, n.type_id, n.scope, n.source_culture, i.culture, i.content FROM note n LEFT JOIN note_i18n i ON i.id = n.id WHERE n.object_id = ? ORDER BY n.id, i.culture', [$io]),
            'property' => $q('SELECT p.id, p.name, p.scope, p.source_culture, i.culture, i.value FROM property p LEFT JOIN property_i18n i ON i.id = p.id WHERE p.object_id = ? ORDER BY p.id, i.culture', [$io]),
            'relation' => $q('SELECT * FROM relation WHERE subject_id = ? OR object_id = ? ORDER BY id', [$io, $io]),
            'object_term_relation' => $q('SELECT * FROM object_term_relation WHERE object_id = ? ORDER BY id', [$io]),
            'status' => $q('SELECT * FROM status WHERE object_id = ? ORDER BY id', [$io]),
        ];
    };
    $diff = static function (array $a, array $b): array {
        $out = [];
        foreach ($a as $table => $rows) {
            if ($rows != $b[$table]) {
                $out[] = $table;
            }
        }

        return $out;
    };
    // Términos de niveles y tipos de evento (sin lft/rgt: altas en otras taxonomías renumeran el nested set).
    $termsFp = static fn () => hash('sha256', json_encode($q(
        'SELECT t.id, t.taxonomy_id, t.code, t.parent_id, t.source_culture, i.culture, i.name FROM term t LEFT JOIN term_i18n i ON i.id = t.id
          WHERE t.taxonomy_id IN (?, ?) ORDER BY t.id, i.culture',
        [QubitTaxonomy::LEVEL_OF_DESCRIPTION_ID, QubitTaxonomy::EVENT_TYPE_ID]
    )));
    $actorName = static fn (int $id) => $one("SELECT authorized_form_of_name FROM actor_i18n WHERE id = ? AND culture = 'es'", [$id]);

    // --- fixtures (modelo) ----------------------------------------------------------------------------------------------
    $newActor = static function (string $name) use (&$created): QubitActor {
        $a = new QubitActor();
        $a->parentId = QubitActor::ROOT_ID;
        $a->sourceCulture = 'es';
        $a->setAuthorizedFormOfName($name, ['culture' => 'es']);
        $a->save();
        $created['actor'][] = $a->id;

        return $a;
    };
    $newTerm = static function (int $taxonomy, string $name) use (&$created): QubitTerm {
        $t = new QubitTerm();
        $t->parentId = QubitTerm::ROOT_ID;
        $t->taxonomyId = $taxonomy;
        $t->sourceCulture = 'es';
        $t->setName($name, ['culture' => 'es']);
        $t->save();
        $created['term'][] = $t->id;

        return $t;
    };

    try {
        $termsBefore = $termsFp();

        echo "== Tipos de evento por code ==\n";
        $check('Remitente se resuelve por taxonomía + code', $remitenteId, (int) arUnicaucaCatalogingRoleEvents::getType('archivo-historico:remitente')->id);
        $check('Destinatario se resuelve por taxonomía + code', $destinatarioId, (int) arUnicaucaCatalogingRoleEvents::getType('archivo-historico:destinatario')->id);
        try {
            arUnicaucaCatalogingRoleEvents::getType("archivo-historico:inexistente-{$run}");
            $check('un code inexistente falla (no se adivina otro tipo)', 'excepción', 'sin excepción');
        } catch (sfException $e) {
            $check('un code inexistente falla (no se adivina otro tipo)', 'excepción', 'excepción');
        }

        $a = [];
        foreach (range(1, 8) as $n) {
            $a[$n] = $newActor("Actor prueba {$n} {$run}");
        }
        $p1 = $newTerm(QubitTaxonomy::PLACE_ID, "Popayán prueba {$run}");
        $p2 = $newTerm(QubitTaxonomy::PLACE_ID, "Quito prueba {$run}");
        $s1 = $newTerm(QubitTaxonomy::SUBJECT_ID, "Materia prueba {$run}");
        $actorNamesBefore = array_map(static fn ($x) => $actorName($x->id), $a);

        echo "== Login ==\n";
        $login = $request('/index.php/user/login');
        $token = preg_match('/name="_csrf_token" value="([^"]+)"/', $login['body'], $m) ? $m[1] : '';
        $r = $request('/index.php/user/login', $encode([['_csrf_token', (string) $token], ['email', $email], ['password', $password]]));
        $check('login de admin', 302, $r['code']);

        echo "== Formulario de alta ==\n";
        $add = $request('/index.php/informationobject/add');
        $check('GET alta: 200 con la superficie de catalogación', [200, true], [$add['code'], false !== strpos($add['body'], 'ah-cataloging-form')]);
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>'.$add['body']);
        $xp = new DOMXPath($dom);
        // OCULTO-051: Fondo, Sección, Serie, Subserie, Unidad documental compuesta y simple, en ese orden y sin grupos.
        $levelValues = [];
        foreach ($xp->query("//select[@name='levelOfDescription']//option[@value!='']") as $o) {
            $levelValues[] = basename($o->getAttribute('value'));
        }
        $levelSlug = static fn (string $en) => QubitTerm::getById((int) $one(
            'SELECT t.id FROM term t JOIN term_i18n i ON i.id = t.id AND i.culture = ? WHERE t.taxonomy_id = ? AND i.name = ?',
            ['en', QubitTaxonomy::LEVEL_OF_DESCRIPTION_ID, $en]
        ))->slug;
        $archiveSlugs = [$levelSlug('Fonds'), QubitTerm::getById($seccionId)->slug, $levelSlug('Series'), $levelSlug('Subseries'), $levelSlug('Item'), $levelSlug('File')];
        $check('Nivel: el selector ofrece Fondo, Sección, Serie, Subserie, Unidad documental simple y compuesta, en ese orden (OCULTO-051)', $archiveSlugs, $levelValues);
        $check('Nivel: sin grupos de opciones', 0, $xp->query("//select[@name='levelOfDescription']/optgroup")->length);
        $check('Niveles inferiores: la columna Nivel ofrece los mismos seis niveles', 6, $xp->query("//select[@name='updateChildLevels[0][levelOfDescription]']/option[@value!='']")->length);
        $check('Nivel: sin valor por defecto en el alta', 0, $xp->query("//select[@name='levelOfDescription']//option[@selected]")->length);

        echo "== Creación ==\n";
        $form = $serialize($add['body']);
        $check('el formulario incluye los campos adicionales (mismo <form>)', [1, 1, 1], [
            count($get($form, 'title')), count($get($form, 'archivalHistory')), count($get($form, 'accessConditions')),
        ]);
        $signatura = '5640 (Ind. C II -24 mn)';
        $form = $set($form, 'identifier', [$signatura]);
        $form = $set($form, 'levelOfDescription', ['/index.php/'.QubitTerm::getById($seccionId)->slug]);
        $form = $set($form, 'remitentes[]', [$url($a[1]), $url($a[2])]);
        $form = $set($form, 'destinatarios[]', [$url($a[3]), $url($a[4])]);
        $form = $set($form, 'scopeAndContent', ["Carta sobre el envío de víveres.\nSegundo párrafo."]);
        $form = $set($form, 'placeAccessPoints[]', [$url($p1), $url($p2)]);
        $form = $set($form, 'editEvents[0][date]', ['12 de marzo de 1810']);
        $form = $set($form, 'extentAndMedium', ['3 folios']);
        $form = $set($form, 'isadNotes[0][content]', ['Manuscrito. Original; Copia Digitalizada']);
        $r = $save('/index.php/informationobject/add', $form);
        $check('POST alta redirige a la descripción creada', [302, true], [$r['code'], null !== $r['id']]);
        $io = (int) $r['id'];
        $created['io'][] = $io;

        $check('Signatura exacta en identifier', $signatura, $one('SELECT identifier FROM information_object WHERE id = ?', [$io]));
        $check('Nivel = Sección', $seccionId, (int) $one('SELECT level_of_description_id FROM information_object WHERE id = ?', [$io]));
        $check('Título vacío (no se genera ni se copia la Signatura)', null, $i18n($io, 'title'));
        $fileId = (int) $one(
            'SELECT t.id FROM term t JOIN term_i18n i ON i.id = t.id AND i.culture = ? WHERE t.taxonomy_id = ? AND i.name = ?',
            ['en', QubitTaxonomy::LEVEL_OF_DESCRIPTION_ID, 'File']
        );
        $itemId = (int) $one(
            'SELECT t.id FROM term t JOIN term_i18n i ON i.id = t.id AND i.culture = ? WHERE t.taxonomy_id = ? AND i.name = ?',
            ['en', QubitTaxonomy::LEVEL_OF_DESCRIPTION_ID, 'Item']
        );
        $sameSignature = $serialize($request('/index.php/informationobject/add')['body']);
        $sameSignature = $set($sameSignature, 'identifier', [$signatura]);
        $sameSignature = $set($sameSignature, 'levelOfDescription', ['/index.php/'.QubitTerm::getById($fileId)->slug]);
        // KAN-164: crear una unidad documental exige Folios; se envían para que este caso pruebe solo la signatura.
        $sameSignature = $set($sameSignature, 'extentAndMedium', ['2 folios']);
        $r = $save('/index.php/informationobject/add', $sameSignature);
        $check('la misma signatura se permite en una unidad documental nueva', 302, $r['code']);
        $unit = (int) $r['id'];
        $created['io'][] = $unit;
        $check('el título de una unidad documental se rellena con la signatura', $signatura, $i18n($unit, 'title'));
        $duplicate = $serialize($request('/index.php/informationobject/add')['body']);
        $duplicate = $set($duplicate, 'identifier', [$signatura]);
        $duplicate = $set($duplicate, 'levelOfDescription', ['/index.php/'.QubitTerm::getById($itemId)->slug]);
        $duplicate = $set($duplicate, 'extentAndMedium', ['2 folios']);
        $r = $save('/index.php/informationobject/add', $duplicate);
        $check('una signatura repetida entre unidades simples y compuestas no se guarda', [200, true], [
            $r['code'], false !== strpos($r['body'], 'Esta signatura ya está asignada a otra unidad documental.'),
        ]);
        $check('Contenido en scopeAndContent', "Carta sobre el envío de víveres.\nSegundo párrafo.", $i18n($io, 'scope_and_content'));
        $check('Folios en extentAndMedium', '3 folios', $i18n($io, 'extent_and_medium'));
        $places = array_map('intval', $col('SELECT r.term_id FROM object_term_relation r JOIN term t ON t.id = r.term_id WHERE r.object_id = ? AND t.taxonomy_id = ? ORDER BY r.term_id', [$io, QubitTaxonomy::PLACE_ID]));
        $check('Lugares de procedencia', [(int) $p1->id, (int) $p2->id], $places);
        $show = $request($url(QubitInformationObject::getById($io)));
        $check('resumen de ficha reemplaza Productor por Lugares', [true, true], [
            false !== strpos($show['body'], '>Lugares</span>'),
            false !== strpos($show['body'], '>Productor</span>') ? false : true,
        ]);
        $check('Fecha: un evento Creación sin actor, solo con la expresión', [[
            'type_id' => QubitTerm::CREATION_ID, 'actor_id' => null, 'start_date' => null, 'end_date' => null, 'date' => '12 de marzo de 1810',
        ]], array_map(static function ($e) {
            $e['type_id'] = (int) $e['type_id'];

            return $e;
        }, $q("SELECT e.type_id, e.actor_id, e.start_date, e.end_date, i.date FROM event e JOIN event_i18n i ON i.id = e.id WHERE e.object_id = ? AND e.type_id NOT IN (?, ?)", [$io, $remitenteId, $destinatarioId])));
        $check('Observaciones: una nota general con el texto completo', [['type_id' => QubitTerm::GENERAL_NOTE_ID, 'content' => 'Manuscrito. Original; Copia Digitalizada']], array_map(static function ($n) {
            $n['type_id'] = (int) $n['type_id'];

            return $n;
        }, $q('SELECT n.type_id, i.content FROM note n JOIN note_i18n i ON i.id = n.id WHERE n.object_id = ?', [$io])));
        $check('Remitentes exactos', [(int) $a[1]->id, (int) $a[2]->id], $roleActors($io, $remitenteId));
        $check('Destinatarios exactos', [(int) $a[3]->id, (int) $a[4]->id], $roleActors($io, $destinatarioId));
        $check('eventos de rol sin fecha', 0, $roleDated($io));

        echo "== Edición: Remitente / Destinatario ==\n";
        // Otros eventos que la edición no debe tocar: un evento de Custodia con actor (otro tipo) y el productor (Creación).
        $custody = new QubitEvent();
        $custody->objectId = $io;
        $custody->typeId = QubitTerm::CUSTODY_ID;
        $custody->actorId = $a[8]->id;
        $custody->indexOnSave = false;
        $custody->save();
        // OCULTO-047: el formulario no ofrece Productor; el que ya tenga la ficha se siembra con el modelo.
        $addProducer($io, $a[8]);
        $edit = $request($editPath($io));
        $form = $serialize($edit['body']);
        $check('el formulario de edición carga los Remitentes', [$url($a[1]), $url($a[2])], $get($form, 'remitentes[]'));
        $check('el formulario de edición carga los Destinatarios', [$url($a[3]), $url($a[4])], $get($form, 'destinatarios[]'));
        $r = $save($editPath($io), $form);
        $check('guardar sin cambios de rol', 302, $r['code']);
        $before = $snapshot($io, ['scope_and_content']);
        $keptDestinatario = (int) $one('SELECT id FROM event WHERE object_id = ? AND type_id = ? AND actor_id = ?', [$io, $destinatarioId, $a[3]->id]);
        $others = $q('SELECT e.*, i.date FROM event e LEFT JOIN event_i18n i ON i.id = e.id WHERE e.object_id = ? AND e.type_id NOT IN (?, ?) ORDER BY e.id', [$io, $remitenteId, $destinatarioId]);
        $check('hay 3 eventos ajenos a los roles (fecha, productor, custodia)', 3, count($others));

        $form = $serialize($request($editPath($io))['body']);
        // Remitentes [1, 2] → [5, 6]: se reemplaza 1 por 5, se quita 2 y se añade 6. Destinatarios [3, 4] → [3, 7].
        $form = $set($form, 'remitentes[]', [$url($a[5]), $url($a[6])]);
        $form = $set($form, 'destinatarios[]', [$url($a[3]), $url($a[7])]);
        $form = $set($form, 'scopeAndContent', ['Contenido editado.']);
        $r = $save($editPath($io), $form);
        $check('POST edición', 302, $r['code']);
        $check('Remitentes tras reemplazar/quitar/añadir', [(int) $a[5]->id, (int) $a[6]->id], $roleActors($io, $remitenteId));
        $check('Destinatarios tras reemplazar uno', [(int) $a[3]->id, (int) $a[7]->id], $roleActors($io, $destinatarioId));
        $check('el Destinatario conservado mantiene su evento (sin duplicar)', $keptDestinatario, (int) $one('SELECT id FROM event WHERE object_id = ? AND type_id = ? AND actor_id = ?', [$io, $destinatarioId, $a[3]->id]));
        $check('eventos de rol sin fecha tras editar', 0, $roleDated($io));
        $check('Creación, fecha y Custodia intactos', $others, $q('SELECT e.*, i.date FROM event e LEFT JOIN event_i18n i ON i.id = e.id WHERE e.object_id = ? AND e.type_id NOT IN (?, ?) ORDER BY e.id', [$io, $remitenteId, $destinatarioId]));
        $check('Contenido actualizado', 'Contenido editado.', $i18n($io, 'scope_and_content'));
        $after = $snapshot($io, ['scope_and_content']);
        unset($before['event'], $after['event']);
        $check('fuera de roles y Contenido, nada más cambió', [], $diff($before, $after));
        $check('ningún actor fue renombrado', $actorNamesBefore, array_map(static fn ($x) => $actorName($x->id), $a));

        echo "== Título vacío en edición ==\n";
        $check('Título sigue vacío tras editar', null, $i18n($io, 'title'));
        $check('la Signatura sigue exacta', $signatura, $one('SELECT identifier FROM information_object WHERE id = ?', [$io]));

        echo "== Validación de nombres ==\n";
        $count = (int) $one('SELECT COUNT(*) FROM information_object');
        $form = $serialize($request('/index.php/informationobject/add')['body']);
        $form = $set($form, 'identifier', ["error-{$run}"]);
        $form = $set($form, 'remitentes[]', ["/index.php/no-existe-{$run}"]);
        $r = $save('/index.php/informationobject/add', $form);
        $check('un nombre que no es un actor no se guarda: el formulario vuelve con el error', [200, true, true], [
            $r['code'],
            false !== strpos($r['body'], 'Uno de los nombres no se pudo guardar'),
            false !== strpos($r['body'], 'remitentes-errors'),
        ]);
        $check('no se creó ninguna descripción', $count, (int) $one('SELECT COUNT(*) FROM information_object'));

        echo "== Campos adicionales ==\n";
        $form = $serialize($request('/index.php/informationobject/add')['body']);
        $form = $set($form, 'identifier', ["AD-{$run}"]);
        $form = $set($form, 'remitentes[]', [$url($a[1])]);
        $form = $set($form, 'scopeAndContent', ['Contenido inicial.']);
        $form = $set($form, 'title', ["Título existente {$run}"]);
        $form = $set($form, 'archivalHistory', ['Historia archivística de prueba.']);
        $form = $set($form, 'accessConditions', ['Acceso libre.']);
        $form = $set($form, 'physicalCharacteristics', ['Papel con manchas.']);
        $form = $set($form, 'languageNotes', ['Escritura procesal.']);
        $form = $set($form, 'language[]', ['es', 'la']);
        $form = $set($form, 'subjectAccessPoints[]', [$url($s1)]);
        $form = $set($form, 'descriptionIdentifier', ["DI-{$run}"]);
        $form = $set($form, 'isadPublicationNotes[0][content]', ['Nota de publicación.']);
        $form = $set($form, 'isadArchivistsNotes[0][content]', ['Nota del archivero.']);
        $form = $set($form, 'alternativeIdentifiers[0][label]', ['Signatura antigua']);
        $form = $set($form, 'alternativeIdentifiers[0][identifier]', ['C II 24']);
        $form = $set($form, 'editEvents[0][date]', ['ca. 1820']);
        $form = $set($form, 'editEvents[0][startDate]', ['1820']);
        $form = $set($form, 'editEvents[0][type]', ['/index.php/accumulation']);
        $r = $save('/index.php/informationobject/add', $form);
        $check('alta con campos adicionales', [302, true], [$r['code'], null !== $r['id']]);
        $io2 = (int) $r['id'];
        $created['io'][] = $io2;
        $addProducer($io2, $a[2]); // OCULTO-047: productor preexistente, que la edición debe conservar
        $check('fecha de Acumulación con inicio normalizado', [QubitTerm::ACCUMULATION_ID, '1820-00-00'], array_map(
            static fn ($v) => is_numeric($v) && (string) (int) $v === (string) $v ? (int) $v : $v,
            array_values($q('SELECT type_id, start_date FROM event WHERE object_id = ? AND type_id = ?', [$io2, QubitTerm::ACCUMULATION_ID])[0] ?? [])
        ));

        $check('la descripción tiene sus datos adicionales (notas de publicación, archivero e idioma, identificador alternativo, idiomas, materia, productor, título)', [
            'notes' => [QubitTerm::LANGUAGE_NOTE_ID, QubitTerm::ARCHIVIST_NOTE_ID, QubitTerm::PUBLICATION_NOTE_ID],
            'alternativeIdentifiers' => ['Signatura antigua'],
            'subjects' => [(int) $s1->id],
            'creators' => [(int) $a[2]->id],
            'title' => "Título existente {$run}",
        ], [
            'notes' => array_map('intval', $col('SELECT type_id FROM note WHERE object_id = ? ORDER BY type_id DESC', [$io2])),
            'alternativeIdentifiers' => $col("SELECT name FROM property WHERE object_id = ? AND scope = 'alternativeIdentifiers'", [$io2]),
            'subjects' => array_map('intval', $col('SELECT r.term_id FROM object_term_relation r JOIN term t ON t.id = r.term_id WHERE r.object_id = ? AND t.taxonomy_id = ?', [$io2, QubitTaxonomy::SUBJECT_ID])),
            'creators' => array_map('intval', $col('SELECT actor_id FROM event WHERE object_id = ? AND type_id = ? AND actor_id IS NOT NULL', [$io2, QubitTerm::CREATION_ID])),
            'title' => $i18n($io2, 'title'),
        ]);

        // Caso A: campos adicionales cerrados (no se tocan); solo cambia Contenido.
        $before = $snapshot($io2, ['scope_and_content']);
        $form = $serialize($request($editPath($io2))['body']);
        $form = $set($form, 'scopeAndContent', ['Contenido cambiado (A).']);
        $r = $save($editPath($io2), $form);
        $check('A: guardar cambiando solo Contenido', 302, $r['code']);
        $check('A: Contenido cambiado', 'Contenido cambiado (A).', $i18n($io2, 'scope_and_content'));
        $check('A: todos los demás datos idénticos (adicionales, roles, fechas, notas, relaciones)', [], $diff($before, $snapshot($io2, ['scope_and_content'])));

        // Caso B: se edita un campo adicional; el resto se conserva.
        $before = $snapshot($io2, ['archival_history']);
        $form = $serialize($request($editPath($io2))['body']);
        $form = $set($form, 'archivalHistory', ['Historia archivística editada (B).']);
        $r = $save($editPath($io2), $form);
        $check('B: guardar cambiando un campo adicional', 302, $r['code']);
        $check('B: Historia archivística cambiada', 'Historia archivística editada (B).', $i18n($io2, 'archival_history'));
        $check('B: todos los demás datos idénticos', [], $diff($before, $snapshot($io2, ['archival_history'])));
        $check('Título existente conservado', "Título existente {$run}", $i18n($io2, 'title'));

        echo "== Tipos de fecha ==\n";
        $termUrl = static fn (int $id) => '/index.php/'.$one('SELECT slug FROM slug WHERE object_id = ?', [$id]);
        $creationUrl = $termUrl(QubitTerm::CREATION_ID);
        $accumulationUrl = $termUrl(QubitTerm::ACCUMULATION_ID);
        // Fechas de la descripción: id de evento → [tipo, expresión, inicio, fin]; también eventos sin actor de otros tipos.
        $dates = static function (int $io) use ($q, $remitenteId, $destinatarioId): array {
            $out = [];
            foreach ($q("SELECT e.id, e.type_id, i.date, e.start_date, e.end_date FROM event e LEFT JOIN event_i18n i ON i.id = e.id AND i.culture = 'es'
                WHERE e.object_id = ? AND e.actor_id IS NULL ORDER BY e.id", [$io]) as $r) {
                $out[(int) $r['id']] = [(int) $r['type_id'], $r['date'], $r['start_date'], $r['end_date']];
            }

            return $out;
        };
        // Estado de "Más opciones de fecha" de la fila de un evento en el HTML del formulario: [abierta, aria-expanded, tipo].
        $moreState = static function (string $html, int $eventId): ?array {
            $dom = new DOMDocument();
            libxml_use_internal_errors(true);
            $dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
            libxml_clear_errors();
            $xp = new DOMXPath($dom);
            $row = $xp->query("//tr[contains(concat(' ', @class, ' '), ' related_obj_{$eventId} ')]")->item(0);
            if (null === $row) {
                return null;
            }
            $more = $xp->query(".//div[contains(@class, 'ah-date-more')]", $row)->item(0);
            $toggle = $xp->query(".//button[contains(@class, 'ah-date-more-toggle')]", $row)->item(0);
            $selected = $xp->query(".//select[contains(@name, '[type]')]/option[@selected]", $more)->item(0);

            return [!$more->hasAttribute('hidden'), $toggle->getAttribute('aria-expanded'), $selected ? $selected->getAttribute('value') : null];
        };
        // Índice de fila (editEvents[N]) del evento en los pares serializados.
        $rowOf = static function (array $pairs, int $eventId) use ($one): ?int {
            $url = '/index.php/'.$one('SELECT slug FROM slug WHERE object_id = ?', [$eventId]);
            foreach ($pairs as [$name, $value]) {
                if ($value === $url && preg_match('/^editEvents\[(\d+)\]\[id\]$/', $name, $m)) {
                    return (int) $m[1];
                }
            }

            return null;
        };

        // Alta con dos fechas: la primera sin tocar el tipo (la fila vacía del formulario) y otra de Acumulación, como la que
        // añade multiRow.js.
        $form = $serialize($request('/index.php/informationobject/add')['body']);
        $check('fila nueva: el tipo predeterminado es Creación', [$creationUrl], $get($form, 'editEvents[0][type]'));
        $form = $set($form, 'identifier', ["FT-{$run}"]);
        $form = $set($form, 'remitentes[]', [$url($a[1])]);
        $form = $set($form, 'destinatarios[]', [$url($a[3])]);
        $form = $set($form, 'editEvents[0][date]', ['marzo de 1801']);
        $form = array_merge($form, [
            ['editEvents[1][date]', 'ca. 1820'], ['editEvents[1][startDate]', '1820'], ['editEvents[1][endDate]', ''],
            ['editEvents[1][type]', $accumulationUrl],
        ]);
        $r = $save('/index.php/informationobject/add', $form);
        $check('alta con dos fechas', [302, true], [$r['code'], null !== $r['id']]);
        $io3 = (int) $r['id'];
        $created['io'][] = $io3;
        $initial = $dates($io3);
        $ids = array_keys($initial);
        [$creationEvent, $accumulationEvent] = $ids;
        $check('nueva fecha sin elegir tipo → Creación; la otra → Acumulación', [
            [QubitTerm::CREATION_ID, 'marzo de 1801', null, null],
            [QubitTerm::ACCUMULATION_ID, 'ca. 1820', '1820-00-00', null],
        ], array_values($initial));

        // Una fecha de otro tipo existente (Custodia), como las que puede traer una importación, y un evento con actor de otro tipo.
        $custody = new QubitEvent();
        $custody->objectId = $io3;
        $custody->typeId = QubitTerm::CUSTODY_ID;
        $custody->setDate('Custodia hacia 1830', ['culture' => 'es']);
        $custody->sourceCulture = 'es';
        $custody->indexOnSave = false;
        $custody->save();
        $custodyEvent = (int) $custody->id;
        $publication = new QubitEvent();
        $publication->objectId = $io3;
        $publication->typeId = QubitTerm::PUBLICATION_ID;
        $publication->actorId = $a[8]->id;
        $publication->indexOnSave = false;
        $publication->save();

        $edit = $request($editPath($io3))['body'];
        $check('fecha Creación: "Más opciones" cerrada', [false, 'false', $creationUrl], $moreState($edit, $creationEvent));
        $check('fecha Acumulación: "Más opciones" abierta con su tipo', [true, 'true', $accumulationUrl], $moreState($edit, $accumulationEvent));
        $check('fecha Custodia: "Más opciones" abierta con su tipo (no se transforma)', [true, 'true', $termUrl(QubitTerm::CUSTODY_ID)], $moreState($edit, $custodyEvent));
        preg_match_all('/id="(ah-date-more-[^"]+)"/', $edit, $m);
        $check('ids de las expansiones únicos (3 fechas + fila vacía)', 4, count(array_unique($m[1])));

        // Guardar otros cambios (Contenido) con las expansiones tal como llegan: todos los tipos y valores se conservan.
        $before = $snapshot($io3, ['scope_and_content']);
        $datesBefore = $dates($io3);
        $form = $serialize($edit);
        $form = $set($form, 'scopeAndContent', ['Cambio ajeno a las fechas.']);
        $r = $save($editPath($io3), $form);
        $check('guardar otros cambios', 302, $r['code']);
        $check('las tres fechas conservan exactamente tipo, expresión e inicio/fin', $datesBefore, $dates($io3));
        $check('nada más cambió (eventos de rol, Publicación, notas, relaciones...)', [], $diff($before, $snapshot($io3, ['scope_and_content'])));

        // Cambio explícito: Creación → Acumulación y Acumulación → Creación; Custodia sin tocar.
        $form = $serialize($request($editPath($io3))['body']);
        $form = $set($form, "editEvents[{$rowOf($form, $creationEvent)}][type]", [$accumulationUrl]);
        $form = $set($form, "editEvents[{$rowOf($form, $accumulationEvent)}][type]", [$creationUrl]);
        $before = $snapshot($io3);
        $r = $save($editPath($io3), $form);
        $check('guardar cambio de tipos', 302, $r['code']);
        $expected = $datesBefore;
        $expected[$creationEvent][0] = QubitTerm::ACCUMULATION_ID;
        $expected[$accumulationEvent][0] = QubitTerm::CREATION_ID;
        $check('Creación ↔ Acumulación cambiados; expresión, inicio/fin y Custodia intactos', $expected, $dates($io3));
        $after = $snapshot($io3);
        $rolesAndOthers = static fn (array $snap) => array_values(array_filter($snap['event'], static fn ($e) => null !== $e['actor_id']));
        $check('Remitente, Destinatario y Publicación intactos', $rolesAndOthers($before), $rolesAndOthers($after));
        unset($before['event'], $after['event']);
        $check('fuera de los tipos de fecha, nada más cambió', [], $diff($before, $after));

        echo "== Error de validación: se conserva lo enviado ==\n";
        // Campos que el catalogador escribió y que deben volver tal cual cuando el servidor devuelve el formulario con un error
        // (aquí, un Remitente que no es un actor). Los nombres con [] y las filas de Fecha/Observaciones comparan todos sus valores.
        $sentFields = static function (array $pairs): array {
            $keep = [];
            foreach ($pairs as [$name, $value]) {
                if (preg_match('/^(identifier|levelOfDescription|scopeAndContent|extentAndMedium|title|archivalHistory|remitentes\[\]|destinatarios\[\]|placeAccessPoints\[\]|subjectAccessPoints\[\]|creators\[\])$/', $name)
                    || preg_match('/^editEvents\[\d+\]\[(id|date|startDate|endDate|type)\]$/', $name)
                    || preg_match('/^(isadNotes|isadPublicationNotes|isadArchivistsNotes)\[\d+\]\[(id|content)\]$/', $name)
                    || preg_match('/^alternativeIdentifiers\[\d+\]\[(id|label|identifier)\]$/', $name)
                    || preg_match('/^updateChildLevels\[\d+\]\[(identifier|levelOfDescription|title|date)\]$/', $name)) {
                    $keep[] = [$name, $value];
                }
            }
            // Se compara el conjunto: el orden de los pares en el HTML no es un dato del usuario.
            sort($keep);

            return $keep;
        };
        // Filas de Fecha y Observaciones sin contenido (la fila vacía final) no son datos del usuario.
        $withoutEmptyRows = static function (array $pairs): array {
            $rows = [];
            $valueFields = [
                'editEvents' => ['date', 'startDate', 'endDate'], 'isadNotes' => ['content'], 'isadPublicationNotes' => ['content'],
                'isadArchivistsNotes' => ['content'], 'alternativeIdentifiers' => ['label', 'identifier'],
                'updateChildLevels' => ['identifier', 'levelOfDescription', 'title', 'extentAndMedium', 'date'],
            ];
            $pattern = '/^('.implode('|', array_keys($valueFields)).')\[(\d+)\]\[(\w+)\]$/';
            foreach ($pairs as [$name, $value]) {
                if (preg_match($pattern, $name, $m)) {
                    $rows[$m[1]][$m[2]][$m[3]] = $value;
                }
            }
            $out = [];
            foreach ($pairs as [$name, $value]) {
                if (preg_match($pattern, $name, $m)) {
                    $row = $rows[$m[1]][$m[2]];
                    $filled = '' !== ($row['id'] ?? '') || '' !== implode('', array_map(static fn ($f) => $row[$f] ?? '', $valueFields[$m[1]]));
                    if (!$filled) {
                        continue;
                    }
                }
                $out[] = [$name, $value];
            }

            return $out;
        };
        $invalid = "/index.php/no-existe-{$run}";

        // Alta.
        $count = (int) $one('SELECT COUNT(*) FROM information_object');
        $form = $serialize($request('/index.php/informationobject/add')['body']);
        $form = $set($form, 'identifier', ["ERR-{$run} (Ind. C II -24 mn)"]);
        $form = $set($form, 'levelOfDescription', ['/index.php/'.QubitTerm::getById($seccionId)->slug]);
        $form = $set($form, 'remitentes[]', [$url($a[1]), $invalid]);
        $form = $set($form, 'destinatarios[]', [$url($a[3]), $url($a[4])]);
        $form = $set($form, 'scopeAndContent', ["Contenido sin guardar.\nCon dos líneas."]);
        $form = $set($form, 'placeAccessPoints[]', [$url($p1), $url($p2)]);
        $form = $set($form, 'editEvents[0][date]', ['12 de marzo de 1810']);
        $form = $set($form, 'editEvents[0][startDate]', ['1810-03-12']);
        $form = $set($form, 'editEvents[0][endDate]', ['1810-03-12']);
        $form = array_merge($form, [
            ['editEvents[1][date]', 'ca. 1820'], ['editEvents[1][startDate]', '1820'], ['editEvents[1][endDate]', '1825'],
            ['editEvents[1][type]', $accumulationUrl],
        ]);
        $form = $set($form, 'extentAndMedium', ['4 folios']);
        $form = $set($form, 'isadNotes[0][content]', ['Manuscrito. Original']);
        $form = array_merge($form, [['isadNotes[1][type]', (string) QubitTerm::GENERAL_NOTE_ID], ['isadNotes[1][content]', "Segunda observación\ncon salto de línea."]]);
        $form = $set($form, 'title', ["Título sin guardar {$run}"]);
        $form = $set($form, 'archivalHistory', ['Historia sin guardar.']);
        $form = $set($form, 'subjectAccessPoints[]', [$url($s1)]);
        $form = $set($form, 'isadPublicationNotes[0][content]', ['Nota de publicación sin guardar.']);
        $form = $set($form, 'isadArchivistsNotes[0][content]', ['Nota del archivero sin guardar.']);
        $form = $set($form, 'alternativeIdentifiers[0][label]', ['Signatura antigua']);
        $form = $set($form, 'alternativeIdentifiers[0][identifier]', ['C II 24']);
        $form = $set($form, 'updateChildLevels[0][identifier]', ["HIJO-{$run}"]);
        $form = $set($form, 'updateChildLevels[0][title]', ['Nivel inferior sin guardar']);
        // KAN-173 (H-06): el hijo respeta la jerarquía; dentro de una Sección cabe una Serie, no otra Sección.
        $form = $set($form, 'updateChildLevels[0][levelOfDescription]', [(string) $one(
            'SELECT t.id FROM term t JOIN term_i18n i ON i.id = t.id AND i.culture = ? WHERE t.taxonomy_id = ? AND i.name = ?',
            ['en', QubitTaxonomy::LEVEL_OF_DESCRIPTION_ID, 'Series']
        )]);
        $r = $save('/index.php/informationobject/add', $form);
        $check('alta con error: vuelve el formulario con el error', [200, true], [$r['code'], false !== strpos($r['body'], 'remitentes-errors')]);
        $check('alta con error: no se creó nada', $count, (int) $one('SELECT COUNT(*) FROM information_object'));
        $returned = $serialize($r['body']);
        $check('alta con error: la expansión de la fecha de Acumulación vuelve abierta, la de Creación cerrada', [[true, 'true', $accumulationUrl], [false, 'false', $creationUrl]], array_map(
            static function (int $row) use ($r) {
                preg_match('#<button\s+type="button"\s+class="ah-date-more-toggle"\s+aria-expanded="(\w+)"\s+aria-controls="ah-date-more-'.$row.'">.*?<div class="ah-date-more" id="ah-date-more-'.$row.'"( hidden)?>.*?<option value="([^"]+)" selected#s', $r['body'], $m);

                return [!isset($m[2]) || '' === $m[2], $m[1] ?? null, $m[3] ?? null];
            },
            [1, 0]
        ));
        $expected = $withoutEmptyRows($sentFields($set($form, 'remitentes[]', [$url($a[1])])));
        $back = $withoutEmptyRows($sentFields($serialize($r['body'])));
        $check('alta con error: todo lo enviado vuelve igual (salvo el nombre inválido)', $expected, $back);
        $check('alta con error: la fila vacía para seguir añadiendo fechas sigue presente', true, in_array('editEvents[2][date]', array_column($returned, 0), true));

        // Reenviar el formulario devuelto tal cual (el catalogador corrige el error y guarda): se guarda lo que había escrito.
        $r = $save('/index.php/informationobject/add', $returned);
        $check('alta reenviada tras el error: se guarda', [302, true], [$r['code'], null !== $r['id']]);
        $io4 = (int) $r['id'];
        $created['io'][] = $io4;
        $created['io'][] = (int) $one('SELECT id FROM information_object WHERE identifier = ?', ["HIJO-{$run}"]);
        $check('alta reenviada: fechas con sus tipos, roles, lugares, notas, identificador alternativo y nivel inferior', [
            'dates' => [[QubitTerm::CREATION_ID, '12 de marzo de 1810', '1810-03-12', '1810-03-12'], [QubitTerm::ACCUMULATION_ID, 'ca. 1820', '1820-00-00', '1825-00-00']],
            'remitentes' => [(int) $a[1]->id],
            'destinatarios' => [(int) $a[3]->id, (int) $a[4]->id],
            'places' => [(int) $p1->id, (int) $p2->id],
            'notes' => [
                [QubitTerm::PUBLICATION_NOTE_ID, 'Nota de publicación sin guardar.'], [QubitTerm::ARCHIVIST_NOTE_ID, 'Nota del archivero sin guardar.'],
                [QubitTerm::GENERAL_NOTE_ID, 'Manuscrito. Original'], [QubitTerm::GENERAL_NOTE_ID, "Segunda observación\ncon salto de línea."],
            ],
            'altId' => ['Signatura antigua'],
            'child' => 'Nivel inferior sin guardar',
        ], [
            'dates' => array_values($dates($io4)),
            'remitentes' => $roleActors($io4, $remitenteId),
            'destinatarios' => $roleActors($io4, $destinatarioId),
            'places' => array_map('intval', $col('SELECT r.term_id FROM object_term_relation r JOIN term t ON t.id = r.term_id WHERE r.object_id = ? AND t.taxonomy_id = ? ORDER BY r.term_id', [$io4, QubitTaxonomy::PLACE_ID])),
            'notes' => array_map(static fn ($n) => [(int) $n['type_id'], $n['content']], $q("SELECT n.type_id, i.content FROM note n JOIN note_i18n i ON i.id = n.id WHERE n.object_id = ? ORDER BY n.type_id, n.id", [$io4])),
            'altId' => $col("SELECT name FROM property WHERE object_id = ? AND scope = 'alternativeIdentifiers'", [$io4]),
            'child' => $one("SELECT i.title FROM information_object io JOIN information_object_i18n i ON i.id = io.id WHERE io.parent_id = ? AND io.identifier = ?", [$io4, "HIJO-{$run}"]),
        ]);

        // Edición: se modifican filas existentes (fecha y observación), se añaden otras y se envía con el error.
        $form = $serialize($request($editPath($io3))['body']);
        $form = $set($form, 'remitentes[]', array_merge($get($form, 'remitentes[]'), [$invalid]));
        $form = $set($form, 'scopeAndContent', ['Edición sin guardar.']);
        $existingRow = $rowOf($form, $creationEvent);
        $form = $set($form, "editEvents[{$existingRow}][date]", ['expresión editada sin guardar']);
        $form = $set($form, "editEvents[{$existingRow}][type]", [$creationUrl]);
        $newRow = count(array_filter($form, static fn ($p) => preg_match('/^editEvents\[\d+\]\[date\]$/', $p[0]))) - 1;
        $form = $set($form, "editEvents[{$newRow}][date]", ['fecha nueva sin guardar']);
        $form = $set($form, "editEvents[{$newRow}][startDate]", ['1850']);
        $form = $set($form, "editEvents[{$newRow}][type]", [$accumulationUrl]);
        $form = $set($form, 'isadNotes[0][content]', ['Observación nueva sin guardar']);
        $datesBefore = $dates($io3);
        $r = $save($editPath($io3), $form);
        $check('edición con error: vuelve el formulario con el error', [200, true], [$r['code'], false !== strpos($r['body'], 'remitentes-errors')]);
        $expected = $withoutEmptyRows($sentFields($set($form, 'remitentes[]', array_values(array_diff($get($form, 'remitentes[]'), [$invalid])))));
        $back = $withoutEmptyRows($sentFields($serialize($r['body'])));
        $check('edición con error: todo lo enviado vuelve igual (filas existentes editadas y nuevas incluidas)', $expected, $back);
        $check('edición con error: no se guardó nada de las fechas', $datesBefore, $dates($io3));
        $r = $save($editPath($io3), $serialize($r['body']));
        $check('edición reenviada tras el error: se guarda', 302, $r['code']);
        $expected = $datesBefore;
        $expected[$creationEvent][1] = 'expresión editada sin guardar';
        $expected[$creationEvent][0] = QubitTerm::CREATION_ID;
        $after = $dates($io3);
        $newEvents = array_diff_key($after, $datesBefore);
        $check('edición reenviada: la fila existente se actualiza en su mismo evento y la nueva se crea una sola vez', [
            $expected, [[QubitTerm::ACCUMULATION_ID, 'fecha nueva sin guardar', '1850-00-00', null]],
        ], [array_intersect_key($after, $datesBefore), array_values($newEvents)]);
        $check('edición reenviada: observación nueva guardada', ['Observación nueva sin guardar'], $col('SELECT i.content FROM note n JOIN note_i18n i ON i.id = n.id WHERE n.object_id = ? AND n.type_id = ?', [$io3, QubitTerm::GENERAL_NOTE_ID]));

        echo "== Jerarquía: alta como hijo (flujo nativo ?parent=) ==\n";
        // Padre creado por el propio formulario; el hijo entra por el enlace nativo "Agregar nuevo" de su ficha.
        $form = $serialize($request('/index.php/informationobject/add')['body']);
        $form = $set($form, 'identifier', ["PADRE-{$run}"]);
        $r = $save('/index.php/informationobject/add', $form);
        $parentIo = (int) $r['id'];
        $created['io'][] = $parentIo;
        $parentSlug = $one('SELECT slug FROM slug WHERE object_id = ?', [$parentIo]);
        $check('la ficha del padre enlaza al alta de un hijo', true, false !== strpos($request("/index.php/{$parentSlug}")['body'], "informationobject/add?parent={$parentSlug}"));
        $addChild = $request('/index.php/informationobject/add?parent='.rawurlencode($parentSlug));
        $form = $serialize($addChild['body']);
        $check('alta como hijo: el formulario lleva el padre (hidden nativo `parent`) y el token CSRF', [[$parentSlug], 1], [$get($form, 'parent'), count($get($form, '_csrf_token'))]);
        $form = $set($form, 'identifier', ["HIJO-{$run}-B"]);
        $form = $set($form, 'scopeAndContent', ['Hijo creado desde el padre.']);
        $form = $set($form, 'remitentes[]', [$url($a[1])]);
        $r = $save('/index.php/informationobject/add?parent='.rawurlencode($parentSlug), $form);
        $child = (int) $r['id'];
        $created['io'][] = $child;
        $check('alta como hijo: parent_id = id del padre', $parentIo, (int) $one('SELECT parent_id FROM information_object WHERE id = ?', [$child]));
        $form = $serialize($request($editPath($child))['body']);
        $check('edición del hijo: lleva serialNumber y token CSRF, y no un `parent` que pudiera moverlo', [1, 1, []], [
            count($get($form, 'serialNumber')), count($get($form, '_csrf_token')), $get($form, 'parent'),
        ]);
        $form = $set($form, 'scopeAndContent', ['Contenido del hijo editado.']);
        $r = $save($editPath($child), $form);
        $check('edición del hijo: se guarda y parent_id no cambia', [302, $parentIo, 'Contenido del hijo editado.'], [
            $r['code'], (int) $one('SELECT parent_id FROM information_object WHERE id = ?', [$child]), $i18n($child, 'scope_and_content'),
        ]);

        echo "== Jerarquía: cascada «Pertenece a» (Fondo → Sección → Serie → Subserie) ==\n";
        // Fondo y Sección de prueba creados con el modelo; la cascada solo cambia el hidden nativo `parent`.
        $fondsId = (int) $one(
            'SELECT t.id FROM term t JOIN term_i18n i ON i.id = t.id AND i.culture = ? WHERE t.taxonomy_id = ? AND i.name = ?',
            ['en', QubitTaxonomy::LEVEL_OF_DESCRIPTION_ID, 'Fonds']
        );
        $newIo = static function (int $parentId, int $levelId, string $identifier) use (&$created): int {
            $o = new QubitInformationObject();
            $o->parentId = $parentId;
            $o->levelOfDescriptionId = $levelId;
            $o->sourceCulture = 'es';
            $o->identifier = $identifier;
            $o->setTitle("Título {$identifier}", ['culture' => 'es']);
            $o->save();
            $created['io'][] = $o->id;

            return (int) $o->id;
        };
        $fondo = $newIo(QubitInformationObject::ROOT_ID, $fondsId, "FONDO-{$run}");
        $seccion = $newIo($fondo, $seccionId, "SECCION-{$run}");
        $xq = static function (string $html, string $query) {
            $d = new DOMDocument();
            libxml_use_internal_errors(true);
            $d->loadHTML('<?xml encoding="utf-8"?>'.$html);
            libxml_clear_errors();

            return [(new DOMXPath($d))->query($query), $d];
        };
        $slugOf = static fn (int $id) => $one('SELECT slug FROM slug WHERE object_id = ?', [$id]);

        $page = $request('/index.php/informationobject/add')['body'];
        [$cascade] = $xq($page, '//fieldset[@data-ah-parent-cascade]');
        $data = 1 === $cascade->length ? json_decode($cascade->item(0)->getAttribute('data-ah-parent-cascade'), true) : null;
        $byId = array_column($data['items'] ?? [], null, 'id');
        $check('cascada: el alta la trae oculta (sin JavaScript no se ve)', [1, true], [$cascade->length, 1 === $cascade->length && $cascade->item(0)->hasAttribute('hidden')]);
        $check('cascada: el fondo y la sección de prueba están, con su padre y su nivel (0 Fondo, 1 Sección)', [[0, QubitInformationObject::ROOT_ID], [1, $fondo]], [
            [$byId[$fondo]['level'] ?? null, $byId[$fondo]['parent'] ?? null], [$byId[$seccion]['level'] ?? null, $byId[$seccion]['parent'] ?? null],
        ]);
        $check('cascada: los selects no tienen name (no añaden nada al POST)', 0, $xq($page, "//fieldset[@data-ah-parent-cascade]//select[@name]")[0]->length);

        // Lo que haría el script al elegir Fondo → Sección: poner la URL de la sección en `parent`.
        $form = $serialize($page);
        $form = $set($form, 'parent', [$byId[$seccion]['url'] ?? '']);
        $form = $set($form, 'identifier', ["CASCADA-{$run}"]);
        $r = $save('/index.php/informationobject/add', $form);
        $created['io'][] = (int) $r['id'];
        $check('cascada: el alta queda dentro de la sección elegida', [302, $seccion], [$r['code'], (int) $one('SELECT parent_id FROM information_object WHERE id = ?', [(int) $r['id']])]);

        // Solo el fondo, por slug (como llega con ?parent=).
        $form = $set($serialize($page), 'parent', [$slugOf($fondo)]);
        $form = $set($form, 'identifier', ["CASCADA-F-{$run}"]);
        $r = $save('/index.php/informationobject/add', $form);
        $created['io'][] = (int) $r['id'];
        $check('cascada: elegir solo el fondo deja el alta dentro del fondo', $fondo, (int) $one('SELECT parent_id FROM information_object WHERE id = ?', [(int) $r['id']]));

        // Valor manipulado: no es una descripción → se usa el padre con el que se abrió el formulario (nivel superior).
        $form = $set($serialize($page), 'parent', ["/index.php/no-existe-{$run}"]);
        $form = $set($form, 'identifier', ["CASCADA-X-{$run}"]);
        $r = $save('/index.php/informationobject/add', $form);
        $created['io'][] = (int) $r['id'];
        $check('cascada: un parent que no es una descripción cae al nivel superior', [302, QubitInformationObject::ROOT_ID], [
            $r['code'], (int) $one('SELECT parent_id FROM information_object WHERE id = ?', [(int) $r['id']]),
        ]);

        $check('cascada: no aparece al editar', 0, $xq($request($editPath($seccion))['body'], '//fieldset[@data-ah-parent-cascade]')[0]->length);

        // Regla de niveles (servidor): el padre debe ser de un nivel superior. Una Sección enviada con una Serie como padre
        // queda dentro del Fondo de esa Serie; una Subserie dentro de esa Serie sí se respeta.
        $seriesTermId = (int) $one(
            'SELECT t.id FROM term t JOIN term_i18n i ON i.id = t.id AND i.culture = ? WHERE t.taxonomy_id = ? AND i.name = ?',
            ['en', QubitTaxonomy::LEVEL_OF_DESCRIPTION_ID, 'Series']
        );
        $subseriesTermId = (int) $one(
            'SELECT t.id FROM term t JOIN term_i18n i ON i.id = t.id AND i.culture = ? WHERE t.taxonomy_id = ? AND i.name = ?',
            ['en', QubitTaxonomy::LEVEL_OF_DESCRIPTION_ID, 'Subseries']
        );
        $serie = $newIo($fondo, $seriesTermId, "SERIE-{$run}");
        $levelUrl = static fn (int $termId) => '/index.php/'.QubitTerm::getById($termId)->slug;
        foreach ([
            'regla de niveles: una Sección con una Serie como padre queda dentro del Fondo' => [$seccionId, $fondo, "REGLA-S-{$run}"],
            'regla de niveles: una Subserie con una Serie como padre se queda en la Serie' => [$subseriesTermId, $serie, "REGLA-SS-{$run}"],
        ] as $label => [$termId, $expectedParent, $identifier]) {
            $form = $set($serialize($page), 'parent', [$slugOf($serie)]);
            $form = $set($form, 'levelOfDescription', [$levelUrl($termId)]);
            $form = $set($form, 'identifier', [$identifier]);
            $r = $save('/index.php/informationobject/add', $form);
            $created['io'][] = (int) $r['id'];
            $check($label, [302, $expectedParent], [$r['code'], (int) $one('SELECT parent_id FROM information_object WHERE id = ?', [(int) $r['id']])]);
        }

        echo "== Ficha adaptable (CAT-03): perfiles, contexto y preservación ==\n";
        $attr = static fn (string $html, string $name) => preg_match('/<div class="ah-cataloging-form"[^>]*?\s'.$name.'="([^"]*)"/s', $html, $m) ? html_entity_decode($m[1]) : null;
        $nodes = static function (string $html, string $query) {
            $d = new DOMDocument();
            libxml_use_internal_errors(true);
            $d->loadHTML('<?xml encoding="utf-8"?>'.$html);
            libxml_clear_errors();

            return [(new DOMXPath($d))->query($query), $d];
        };
        $controls = ['identifier', 'title', 'remitentes[]', 'destinatarios[]', 'placeAccessPoints[]', 'scopeAndContent',
            'extentAndMedium', 'levelOfDescription', 'editEvents[0][date]', 'isadNotes[0][content]', 'accessConditions', 'nameAccessPoints[]'];
        $controlCount = static function (string $html, string $name) use ($nodes): int {
            [$found] = $nodes($html, "//form[@id='editForm']//*[(self::input or self::select or self::textarea) and @name='{$name}']");

            return $found->length;
        };
        $levelId = static fn (string $en) => (int) $one(
            'SELECT t.id FROM term t JOIN term_i18n i ON i.id = t.id AND i.culture = ? WHERE t.taxonomy_id = ? AND i.name = ? AND t.code IS NULL',
            ['en', QubitTaxonomy::LEVEL_OF_DESCRIPTION_ID, $en]
        );
        $levelUrl = static fn (int $id) => '/index.php/'.QubitTerm::getById($id)->slug;

        // Alta limpia: estado inicial sin nivel, perfil general y camino explícito "sin nivel".
        $fresh = $request('/index.php/informationobject/add')['body'];
        $check('alta: estado inicial, perfil general', ['initial', 'general'], [$attr($fresh, 'data-ah-state'), $attr($fresh, 'data-ah-profile')]);
        $check('alta: "Describir sin nivel" existe y es un botón (no envía)', 1, preg_match_all('/<button type="button"[^>]*data-ah-no-level/', $fresh));
        $check('alta: ruta de nivel superior y descripción nueva', [true, true], [
            false !== strpos($fresh, 'Nivel superior (sin descripción superior)'), false !== strpos($fresh, '[Nueva descripción]'),
        ]);
        $check('alta: la selección de nivel no es `required` (se puede guardar sin nivel)', 0, $nodes($fresh, "//select[@name='levelOfDescription' and @required]")[0]->length);
        $check('alta: cada control lógico aparece una sola vez en el form', array_fill_keys($controls, 1), array_combine($controls, array_map(static fn ($c) => $controlCount($fresh, $c), $controls)));
        $check('alta: ningún control de datos deshabilitado', 0, $nodes($fresh, "//form[@id='editForm']//*[(self::input or self::select or self::textarea) and @disabled]")[0]->length);
        $check('alta: Productor no se ofrece (OCULTO-047)', 0, $controlCount($fresh, 'creators[]'));
        $check('alta: los campos secundarios siguen en el documento (no se omiten)', 5, $nodes($fresh, "//*[@data-ah-field]")[0]->length);

        // Mapa nivel → perfil: por identidad del término, no por id numérico.
        $map = json_decode((string) $attr($fresh, 'data-ah-level-profiles'), true);
        $expectedMap = [];
        foreach (['Fonds' => 'agrupacion', 'Series' => 'agrupacion', 'Subseries' => 'agrupacion', 'File' => 'unidad', 'Item' => 'unidad'] as $en => $perfil) {
            $expectedMap[$levelUrl($levelId($en))] = $perfil;
        }
        $expectedMap[$levelUrl($seccionId)] = 'agrupacion';
        ksort($expectedMap);
        ksort($map);
        $check('mapa de perfiles: Fondo/Sección/Serie/Subserie = agrupación; Unidad simple/compuesta = unidad; el resto general', $expectedMap, $map);
        $check('mapa de perfiles: Part, Collection y otros niveles no especializados quedan generales', [false, false], [
            isset($map[$levelUrl($levelId('Part'))]), isset($map[$levelUrl($levelId('Collection'))]),
        ]);

        // Edición con nivel existente: perfil correcto desde el inicio, sin estado inicial. $io es una Sección con datos.
        $page = $request($editPath($io))['body'];
        $check('edición de una Sección: perfil agrupación, sin estado inicial', ['ready', 'agrupacion'], [$attr($page, 'data-ah-state'), $attr($page, 'data-ah-profile')]);
        $switch = static function (string $html, string $key) use ($nodes): ?array {
            [$f] = $nodes($html, "//*[@data-ah-field='{$key}']");
            if (0 === $f->length) {
                return null;
            }

            return ['primary' => $f->item(0)->getAttribute('data-ah-primary'), 'keep' => $f->item(0)->hasAttribute('data-ah-keep')];
        };
        $check('edición: Remitente/Destinatario/Lugar con datos quedan marcados para seguir visibles; Título vacío no', [true, true, true, false], [
            $switch($page, 'remitentes')['keep'], $switch($page, 'destinatarios')['keep'], $switch($page, 'placeAccessPoints')['keep'], $switch($page, 'title')['keep'],
        ]);
        $check('edición: Título es prioritario en agrupación; Identificador y roles, en unidad; sin Productor', ['agrupacion', null, 'unidad', 'unidad'], [
            $switch($page, 'title')['primary'], $switch($page, 'creators')['primary'] ?? null, $switch($page, 'identifier')['primary'], $switch($page, 'remitentes')['primary'],
        ]);
        $check('edición: la ruta termina en la descripción editada, con su Signatura como texto seguro (título vacío)', true, 1 === preg_match('/<li aria-current="location">\[5640 \(Ind\. C II -24 mn\)\]/', $page));
        $check('edición: cada control lógico aparece una sola vez', array_fill_keys($controls, 1), array_combine($controls, array_map(static fn ($c) => $controlCount($page, $c), $controls)));

        // Cambio de nivel: Sección → File → sin nivel → Sección. Solo cambia el nivel; todo lo demás se conserva.
        $before = $snapshot($io);
        $originalData = static fn () => [
            $one('SELECT identifier FROM information_object WHERE id = ?', [$io]), $roleActors($io, $remitenteId), $roleActors($io, $destinatarioId),
            array_map('intval', $col('SELECT r.term_id FROM object_term_relation r JOIN term t ON t.id = r.term_id WHERE r.object_id = ? AND t.taxonomy_id = ? ORDER BY r.term_id', [$io, QubitTaxonomy::PLACE_ID])),
        ];
        $dataBefore = $originalData();
        $fileUrl = $levelUrl($levelId('File'));
        // La signatura es única entre unidades documentales: mientras $unit la tenga, la Sección no puede pasar a unidad.
        $r = $save($editPath($io), $set($serialize($request($editPath($io))['body']), 'levelOfDescription', [$fileUrl]));
        $check('cambio de nivel a unidad con la signatura de otra unidad: se rechaza sin guardar', [200, true, []], [
            $r['code'], false !== strpos($r['body'], 'Esta signatura ya está asignada a otra unidad documental.'), $diff($before, $snapshot($io)),
        ]);
        $other = QubitInformationObject::getById($unit);
        $other->identifier = "OTRA-{$run}";
        $other->save();
        foreach ([[$fileUrl, $levelId('File')], ['', null], [$levelUrl($seccionId), $seccionId]] as [$value, $expectedLevel]) {
            $ioColumns = static function () use ($q, $io): array {
                $row = $q('SELECT * FROM information_object WHERE id = ?', [$io])[0];
                unset($row['level_of_description_id']);

                return $row;
            };
            $columnsBefore = $ioColumns();
            $untitled = $snapshot($io, ['title']); // estado previo a este cambio
            $pairs = $serialize($request($editPath($io))['body']);
            $payloadBefore = $pairs;
            $pairs = $set($pairs, 'levelOfDescription', [$value]);
            $r = $save($editPath($io), $pairs);
            $check('cambio de nivel a '.('' === $value ? '"sin nivel"' : basename($value)).': se guarda', 302, $r['code']);
            $check('cambio de nivel: el nivel guardado es el elegido', $expectedLevel, ($l = $one('SELECT level_of_description_id FROM information_object WHERE id = ?', [$io])) ? (int) $l : null);
            // KAN-158: al pasar a unidad documental el título toma la signatura; nada más de i18n cambia.
            $check('cambio de nivel: sólo cambia information_object (nivel); fechas, roles, notas, lugares y demás intactos', ['information_object'], array_values($diff($untitled, $snapshot($io, ['title']))));
            if ($fileUrl === $value) {
                $check('cambio a unidad documental: el título es la signatura (KAN-158)', $signatura, $i18n($io, 'title'));
                $payloadBefore = array_map(static fn ($p) => 'title' === $p[0] ? ['title', $signatura] : $p, $payloadBefore);
            }
            $check('cambio de nivel: en information_object ninguna columna distinta del nivel cambió (padre, identificador, estándar, repositorio, estados...)', $columnsBefore, $ioColumns());
            // serialNumber y el token CSRF cambian en cada carga/guardado: no forman parte del contenido.
            $content = static fn (array $p) => array_values(array_filter($p, static fn ($x) => !in_array($x[0], ['serialNumber', '_csrf_token'], true)));
            $after = $serialize($request($editPath($io))['body']);
            if ($fileUrl === $value) {
                // OCULTO-051: una ficha con nivel Unidad documental compuesta lo conserva seleccionado al reabrirla.
                $check('unidad documental compuesta: la ficha reabierta conserva el nivel seleccionado', [$fileUrl], $get($after, 'levelOfDescription'));
            }
            $check('cambio de nivel: el formulario reabierto reenvía lo mismo, salvo el nivel', $content($set($payloadBefore, 'levelOfDescription', [$value])), $content($set($after, 'levelOfDescription', [$value])));
            $before = $snapshot($io);
        }
        $check('tras el ciclo de niveles, la descripción conserva Signatura, roles y lugares', $dataBefore, $originalData());

        // Error de validación: el formulario vuelve con el nivel enviado, su perfil y todo lo enviado visible/con datos.
        $pairs = $serialize($request($editPath($io))['body']);
        $pairs = $set($pairs, 'levelOfDescription', [$fileUrl]);
        $pairs = $set($pairs, 'remitentes[]', array_merge($get($pairs, 'remitentes[]'), [$invalid]));
        $r = $save($editPath($io), $pairs);
        $check('error: vuelve con el perfil del nivel enviado (unidad) y el error visible', [200, 'unidad', true], [
            $r['code'], $attr($r['body'], 'data-ah-profile'), false !== strpos($r['body'], 'remitentes-errors'),
        ]);
        $check('error: nada se guardó', $levelUrl($seccionId), '/index.php/'.QubitTerm::getById((int) $one('SELECT level_of_description_id FROM information_object WHERE id = ?', [$io]))->slug);
        $check('error: el Remitente con error queda marcado para seguir visible', true, $switch($r['body'], 'remitentes')['keep']);

        // Alta con POST inválido y sin nivel: perfil general, no estado inicial.
        $pairs = $serialize($request('/index.php/informationobject/add')['body']);
        $pairs = $set($pairs, 'remitentes[]', [$invalid]);
        $r = $save('/index.php/informationobject/add', $pairs);
        $check('alta con error y sin nivel: perfil general, ficha visible (no estado inicial)', [200, 'ready', 'general'], [$r['code'], $attr($r['body'], 'data-ah-state'), $attr($r['body'], 'data-ah-profile')]);

        // Contexto jerárquico: alta como hijo, edición del hijo y duplicado.
        $page = $request('/index.php/informationobject/add?parent='.rawurlencode($parentSlug))['body'];
        $check('alta como hijo: la ruta muestra el padre y la descripción nueva; estado inicial', [true, true, 'initial'], [
            false !== strpos($page, "[PADRE-{$run}]"), false !== strpos($page, '[Nueva descripción]'), $attr($page, 'data-ah-state'),
        ]);
        $page = $request($editPath($child))['body'];
        $check('edición del hijo: la ruta muestra padre y descripción editada', [true, true], [
            false !== strpos($page, "[PADRE-{$run}]"), 1 === preg_match('/<li aria-current="location">\[HIJO-'.$run.'-B\]/', $page),
        ]);
        $page = $request('/index.php/informationobject/add?source='.$io)['body'];
        $check('duplicado: perfil del original (Sección → agrupación), sin estado inicial', ['ready', 'agrupacion'], [$attr($page, 'data-ah-state'), $attr($page, 'data-ah-profile')]);
        $check('duplicado: conserva el comportamiento nativo (sourceId y Signatura vacía)', [[(string) $io], ['']], [
            $get($serialize($page), 'sourceId'), $get($serialize($page), 'identifier'),
        ]);

        // Otros estándares: su formulario nativo no se ve afectado (el override es solo de sfIsadPlugin).
        foreach (['RAD', 'DACS'] as $std) {
            $stdId = (int) $one(
                'SELECT t.id FROM term t JOIN term_i18n i ON i.id = t.id AND i.culture = ? WHERE t.taxonomy_id = ? AND i.name LIKE ?',
                ['en', QubitTaxonomy::INFORMATION_OBJECT_TEMPLATE_ID, "{$std}%"]
            );
            $check("estándar {$std}: término de plantilla encontrado", true, $stdId > 0);
            $o = new QubitInformationObject();
            $o->parentId = QubitInformationObject::ROOT_ID;
            $o->sourceCulture = 'es';
            $o->identifier = "STD-{$std}-{$run}";
            $o->setTitle("Estándar {$std} {$run}", ['culture' => 'es']);
            $o->displayStandardId = $stdId;
            $o->save();
            $created['io'][] = $o->id;
            $r = $request($editPath($o->id));
            $check("estándar {$std}: su edición nativa responde 200 y no usa la ficha adaptable", [200, false], [$r['code'], false !== strpos($r['body'], 'ah-cataloging-form')]);
        }

        echo "== Taxonomías ==\n";
        $check('niveles de descripción y tipos de evento sin cambios', $termsBefore, $termsFp());
    } catch (Throwable $e) {
        ++$fails;
        echo 'FAIL  excepción: '.get_class($e).': '.$e->getMessage()."\n";
    } finally {
        foreach (array_reverse($created['io']) as $id) {
            if (null !== $o = QubitInformationObject::getById($id)) {
                $o->delete();
            }
        }
        foreach ($created['actor'] as $id) {
            if (null !== $o = QubitActor::getById($id)) {
                $o->delete();
            }
        }
        foreach ($created['term'] as $id) {
            if (null !== $o = QubitTerm::getById($id)) {
                $o->delete();
            }
        }
        $left = (int) $one('SELECT COUNT(*) FROM actor_i18n WHERE authorized_form_of_name LIKE ?', ["%{$run}"])
            + (int) $one('SELECT COUNT(*) FROM term_i18n WHERE name LIKE ?', ["%{$run}"])
            + (int) $one('SELECT COUNT(*) FROM information_object WHERE identifier LIKE ?', ["%{$run}%"]);
        echo 0 === $left ? "limpieza: datos de prueba eliminados\n" : "WARN  limpieza: quedan {$left} filas de prueba\n";
    }

    echo 0 === $fails ? "RESULTADO: OK\n" : "RESULTADO: {$fails} FAIL\n";

    exit(0 === $fails ? 0 : 1);
})();
