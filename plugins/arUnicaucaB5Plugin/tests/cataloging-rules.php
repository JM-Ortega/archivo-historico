<?php

/*
 * Regresiones de KAN-173 sobre las reglas de catalogación de arUnicaucaB5Plugin: productor preservado, registro de
 * modificaciones, fechas normalizadas, «Agregar nuevos niveles inferiores», textos que no caben o sin caracteres visibles,
 * «Renombrar», «Mover» y las rutas que saltaban las reglas. Conduce las páginas reales por HTTP y observa por SQL.
 *
 * La lanza tests/test-cataloging-rules.sh dentro del servicio `atom` (`php symfony tools:run`). Requiere el registro de
 * modificaciones activo (docker compose run --rm reconcile) y el worker en marcha (el movimiento es un job). El Enter en los
 * autocompletados es JavaScript y no se cubre aquí.
 *
 * Todo lo que crea se borra al terminar, también si falla. Exit: 0 todo PASS; 1 algún FAIL.
 */
(static function (): void {
    $base = rtrim(getenv('CATALOGING_TEST_URL') ?: 'http://nginx', '/');
    $email = getenv('CATALOGING_TEST_EMAIL') ?: 'admin@unicauca.edu.co';
    $password = getenv('CATALOGING_TEST_PASSWORD') ?: 'admin_dev_12345';
    $run = bin2hex(random_bytes(4));
    $fails = 0;
    $created = ['io' => [], 'actor' => [], 'user' => []];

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


    // --- observación y datos de prueba ----------------------------------------------------------------------------------
    $level = static function (string $en) use ($one): int {
        return 'Section' === $en
            ? (int) $one('SELECT id FROM term WHERE taxonomy_id = ? AND code = ?', [QubitTaxonomy::LEVEL_OF_DESCRIPTION_ID, 'archivo-historico:seccion'])
            : (int) $one('SELECT t.id FROM term t JOIN term_i18n i ON i.id = t.id AND i.culture = ? WHERE t.taxonomy_id = ? AND i.name = ? AND t.code IS NULL', ['en', QubitTaxonomy::LEVEL_OF_DESCRIPTION_ID, $en]);
    };
    $levelUrl = static fn (string $en) => '/index.php/'.QubitTerm::getById($level($en))->slug;
    $slug = static fn (int $id) => (string) $one('SELECT slug FROM slug WHERE object_id = ?', [$id]);
    $path = static fn (int $id, string $suffix = '') => '/index.php/'.$slug($id).$suffix;
    $io = static function (string $en, string $identifier, int $parent = QubitInformationObject::ROOT_ID, ?string $title = null) use (&$created, $level): int {
        $o = new QubitInformationObject();
        $o->parentId = $parent;
        $o->levelOfDescriptionId = $level($en);
        $o->sourceCulture = 'es';
        $o->identifier = $identifier;
        $o->setTitle($title ?? $identifier, ['culture' => 'es']);
        $o->save();
        $created['io'][] = $o->id;

        return (int) $o->id;
    };
    $actor = static function (string $name) use (&$created): QubitActor {
        $a = new QubitActor();
        $a->parentId = QubitActor::ROOT_ID;
        $a->sourceCulture = 'es';
        $a->setAuthorizedFormOfName($name, ['culture' => 'es']);
        $a->save();
        $created['actor'][] = $a->id;

        return $a;
    };
    $event = static function (int $ioId, int $type, ?QubitActor $a, ?string $start = null, ?string $end = null, ?string $date = null): int {
        $e = new QubitEvent();
        $e->objectId = $ioId;
        $e->typeId = $type;
        $e->actorId = null === $a ? null : $a->id;
        $e->startDate = $start;
        $e->endDate = $end;
        if (null !== $date) {
            $e->setDate($date, ['culture' => 'es']);
        }
        $e->indexOnSave = false;
        $e->save();

        return (int) $e->id;
    };
    $events = static fn (int $id) => $q('SELECT e.id, e.type_id, e.actor_id, e.start_date, e.end_date, i.date FROM event e LEFT JOIN event_i18n i ON i.id = e.id WHERE e.object_id = ? ORDER BY e.id', [$id]);
    $state = static fn (int $id) => [
        $q('SELECT * FROM information_object WHERE id = ?', [$id]), $q('SELECT * FROM information_object_i18n WHERE id = ? ORDER BY culture', [$id]),
        $events($id), $q('SELECT id FROM note WHERE object_id = ? ORDER BY id', [$id]), $q('SELECT id FROM audit_log WHERE object_id = ? ORDER BY id', [$id]),
    ];
    $count = static fn () => (int) $one('SELECT COUNT(*) FROM information_object');
    $parentOf = static fn (int $id) => (int) $one('SELECT parent_id FROM information_object WHERE id = ?', [$id]);
    $form = static fn (string $p, string $formId = 'editForm') => $serialize($request($p)['body'], $formId);
    $fill = static function (array $pairs, array $values) use ($set): array {
        foreach ($values as $name => $value) {
            $pairs = $set($pairs, $name, (array) $value);
        }

        return $pairs;
    };
    $add = static function (array $values) use ($save, $form, $fill, &$created): array {
        $r = $save('/index.php/informationobject/add', $fill($form('/index.php/informationobject/add'), $values));
        if (null !== $r['id']) {
            $created['io'][] = $r['id'];
        }

        return $r;
    };
    // El POST se rechaza: vuelve el formulario con el mensaje y no se crea nada.
    $rejectedAdd = static function (string $label, array $values, string $message) use ($add, $count, $check): void {
        $before = $count();
        $r = $add($values);
        $check($label, [200, true, 0], [$r['code'], false !== strpos(html_entity_decode($r['body'], ENT_QUOTES), $message), $count() - $before]);
    };

    try {
        echo "== Reglas puras ==\n";
        $parts = static fn (string $v) => null !== arUnicaucaCatalogingRules::dateParts($v);
        $check('fechas admitidas', [], array_values(array_filter(['1810', '1810-03', '1810-03-12', '18100312', '181003', '1810-00-00', '1810-03-00', '1812-02-29'], static fn ($v) => !$parts($v))));
        $check('fechas rechazadas', [], array_values(array_filter(['abc', 'marzo 1810', '12/03/1810', '1810/03/12', '1810-3-5', '1810-02-30', '1810-02-29', '1810-13', '1810-13-45', '1810-00-05', '0000', '810', '1810-', 'ca. 1810', '1810-1830'], $parts)));
        $range = static fn (string $a, string $b) => arUnicaucaCatalogingRules::isInvertedRange(arUnicaucaCatalogingRules::dateParts($a), arUnicaucaCatalogingRules::dateParts($b));
        $check('rangos: invertidos y compatibles con precisión parcial', [true, true, true, false, false, false], [
            $range('1830', '1810'), $range('1810-05', '1810-04'), $range('1810-03-12', '1810-03-11'),
            $range('1830-05', '1830'), $range('1830', '1830-02-01'), $range('1810', '1810'),
        ]);
        $check('sin caracteres visibles', [true, true, true, false, false], array_map([arUnicaucaCatalogingRules::class, 'isBlank'], ['', "\u{00A0}", "\u{200B}\u{FEFF} \t", "A\u{00A0}1", '0']));

        echo "== Login ==\n";
        $login = $request('/index.php/user/login');
        $token = preg_match('/name="_csrf_token" value="([^"]+)"/', $login['body'], $m) ? $m[1] : '';
        $check('login de admin', 302, $request('/index.php/user/login', $encode([['_csrf_token', (string) $token], ['email', $email], ['password', $password]]))['code']);
        $userId = (int) $one('SELECT id FROM user WHERE email = ?', [$email]);
        $userName = (string) $one('SELECT username FROM user WHERE id = ?', [$userId]);

        echo "== H-01: editar conserva el productor y las demás relaciones ==\n";
        [$shared, $dated, $sender, $receiver] = [$actor("Productor compartido {$run}"), $actor("Productor fechado {$run}"), $actor("Remitente {$run}"), $actor("Destinatario {$run}")];
        $recordA = $io('Series', "PROD-A-{$run}");
        $recordB = $io('Series', "PROD-B-{$run}");
        $event($recordA, QubitTerm::CREATION_ID, $shared);
        $event($recordA, QubitTerm::CREATION_ID, $dated, '1810-00-00', '1820-00-00', '1810 a 1820');
        $event($recordA, (int) arUnicaucaCatalogingRoleEvents::getType('archivo-historico:remitente')->id, $sender);
        $event($recordA, (int) arUnicaucaCatalogingRoleEvents::getType('archivo-historico:destinatario')->id, $receiver);
        $event($recordB, QubitTerm::CREATION_ID, $shared);
        $before = [$events($recordA), $events($recordB)];
        $r = $save($path($recordA, '/edit'), $fill($form($path($recordA, '/edit')), ['scopeAndContent' => 'Editado.']));
        $check('guardar la edición', 302, $r['code']);
        $check('productores (con y sin fecha, autoridad compartida), remitente y destinatario idénticos', $before, [$events($recordA), $events($recordB)]);
        // Un cliente que envíe `creators[]` vacío o ajeno tampoco los toca.
        $r = $save($path($recordA, '/edit'), $fill($form($path($recordA, '/edit')), ['creators[]' => '/index.php/'.$sender->slug]));
        $check('un `creators[]` enviado se ignora', [302, $before[0]], [$r['code'], $events($recordA)]);

        echo "== H-02: registro de modificaciones ==\n";
        $check('el registro de modificaciones está activo', '1', (string) $one("SELECT i.value FROM setting s JOIN setting_i18n i ON i.id = s.id AND i.culture = s.source_culture WHERE s.name = 'audit_log_enabled'"));
        $r = $add(['identifier' => "AUD-{$run}", 'levelOfDescription' => $levelUrl('Item'), 'extentAndMedium' => '3 folios']);
        $audited = (int) $r['id'];
        $log = static fn () => $q('SELECT user_id, user_name, action_type_id, created_at FROM audit_log WHERE object_id = ? ORDER BY id', [$audited]);
        $check('el alta queda registrada con usuario y fecha', [[$userId, $userName, QubitTerm::USER_ACTION_CREATION_ID, true]],
            array_map(static fn ($l) => [(int) $l['user_id'], $l['user_name'], (int) $l['action_type_id'], null !== $l['created_at']], $log()));
        $r = $save($path($audited, '/edit'), $fill($form($path($audited, '/edit')), ['scopeAndContent' => 'Cambio.']));
        $entries = $log();
        $check('la modificación queda registrada con su responsable', [302, 2, $userId, QubitTerm::USER_ACTION_MODIFICATION_ID], [$r['code'], count($entries), (int) end($entries)['user_id'], (int) end($entries)['action_type_id']]);
        $page = $request($path($audited, '/informationobject/modifications'));
        $check('detalle de modificaciones visible para quien edita', [200, true], [$page['code'], false !== strpos($page['body'], $userName)]);
        $history = $request('/index.php/search/descriptionUpdates?dateOf=both&repository=');
        $check('Historial (administrador) muestra el responsable', [200, true, true], [$history['code'], false !== strpos($history['body'], 'Responsable'), false !== strpos($history['body'], $userName)]);
        // Publicada: el público lee la ficha, pero no quién la cambió.
        QubitPdo::modify('UPDATE status SET status_id = ? WHERE object_id = ? AND type_id = ?', [QubitTerm::PUBLICATION_STATUS_PUBLISHED_ID, $audited, QubitTerm::STATUS_TYPE_PUBLICATION_ID]);
        $anon = curl_init();
        curl_setopt_array($anon, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120]);
        $anonymous = static function (string $p) use ($anon, $base): array {
            curl_setopt($anon, CURLOPT_URL, $base.$p);
            $body = (string) curl_exec($anon);

            return [curl_getinfo($anon, CURLINFO_HTTP_CODE), $body];
        };
        [$code] = $anonymous($path($audited));
        [$modCode, $modBody] = $anonymous($path($audited, '/informationobject/modifications'));
        // Sin acceso, AtoM responde con la pantalla de ingreso (o 401/403): lo que no puede aparecer es la tabla del registro.
        $denied = static fn (int $c, string $body) => in_array($c, [302, 401, 403], true) || false !== strpos($body, 'ah-login');
        $check('anónimo: lee la ficha publicada pero no sus modificaciones', [200, true, 0], [$code, $denied($modCode, $modBody), substr_count($modBody, '<table')]);
        [$histCode, $histBody] = $anonymous('/index.php/search/descriptionUpdates?dateOf=both&repository=');
        $check('anónimo: sin acceso al Historial', [true, false], [$denied($histCode, $histBody), false !== strpos($histBody, 'ah-updates-table')]);

        echo "== H-04: fechas Desde / Hasta ==\n";
        $dated = static fn (string $s, string $e, string $text = '') => ['identifier' => 'F-'.bin2hex(random_bytes(3))."-{$run}", 'levelOfDescription' => $levelUrl('Item'), 'extentAndMedium' => '3 folios', 'editEvents[0][date]' => $text, 'editEvents[0][startDate]' => $s, 'editEvents[0][endDate]' => $e];
        foreach (['12/03/1810', '1810-02-30', 'abc', 'marzo 1810', '1810-13-45'] as $bad) {
            $rejectedAdd("alta con Desde «{$bad}»: se rechaza con mensaje", $dated($bad, ''), "«{$bad}» no es una fecha válida en «Desde»");
        }
        $rejectedAdd('alta con rango invertido: se rechaza', $dated('1830', '1810'), '«Hasta» (1810) es anterior a «Desde» (1830)');
        $rejectedAdd('fecha textual demasiado larga: mensaje, no HTTP 500', $dated('', '', str_repeat('a', 1100)), 'la fecha o período registrado admite como máximo 1024');
        $stored = static fn (int $id) => array_map(static fn ($e) => [$e['date'], $e['start_date'], $e['end_date']], $events($id));
        foreach ([
            [['1810', '', ''], [[null, '1810-00-00', null]]],
            [['1810-03', '1810-03-12', ''], [[null, '1810-03-00', '1810-03-12']]],
            [[' 18100312 ', '', ''], [[null, '1810-03-12', null]]],
            [['1830-05', '1830', ''], [[null, '1830-05-00', '1830-00-00']]],
            [['', '', 'marzo de 1810, dudoso'], [['marzo de 1810, dudoso', null, null]]],
        ] as [[$s, $e, $text], $expected]) {
            $r = $add($dated($s, $e, $text));
            $check("alta con «{$s}» / «{$e}» / «{$text}»: se guarda sin añadir precisión", [302, $expected], [$r['code'], null === $r['id'] ? null : $stored($r['id'])]);
        }
        $legacy = $io('Item', "LEG-{$run}");
        $event($legacy, QubitTerm::CREATION_ID, null, '1830-00-00', '1810-00-00', 'rango histórico');
        $before = $state($legacy);
        $r = $save($path($legacy, '/edit'), $fill($form($path($legacy, '/edit')), ['editEvents[0][startDate]' => '12/03/1810']));
        $check('edición con fecha inválida: no cambia nada', [200, $before], [$r['code'], $state($legacy)]);
        $datesBefore = $events($legacy);
        $r = $save($path($legacy, '/edit'), $fill($form($path($legacy, '/edit')), ['scopeAndContent' => 'Otro dato.']));
        $check('un rango histórico invertido que no se toca no impide editar otros campos', [302, $datesBefore], [$r['code'], $events($legacy)]);

        // La excepción de fechas históricas solo vale para eventos de la descripción editada.
        $eventRef = static function (array $pairs): string {
            foreach ($pairs as [$name, $value]) {
                if ('editEvents[0][id]' === $name) {
                    return $value;
                }
            }

            return '';
        };
        $foreign = $io('Item', "AJENA-{$run}");
        $legacyForm = $form($path($legacy, '/edit'));
        $foreignBefore = $state($foreign);
        $r = $save($path($foreign, '/edit'), $fill($form($path($foreign, '/edit')), ['editEvents[0][id]' => $eventRef($legacyForm), 'editEvents[0][startDate]' => '1830', 'editEvents[0][endDate]' => '1810']));
        $check('evento ajeno con rango histórico invertido: no se acepta como «ya estaba así»', [200, true, $foreignBefore], [$r['code'], false !== strpos(html_entity_decode($r['body'], ENT_QUOTES), 'es anterior a «Desde»'), $state($foreign)]);

        // El estándar descriptivo no se cambia desde el formulario (llevaría la edición al formulario de otro estándar).
        $formPairs = $form($path($legacy, '/edit'));
        $check('el formulario ya no ofrece «Estándar a mostrar»', [], array_values(array_filter($formPairs, static fn ($p) => 0 === strpos($p[0], 'displayStandard'))));
        $std = (int) $one("SELECT t.id FROM term t JOIN term_i18n i ON i.id = t.id AND i.culture = 'en' WHERE t.taxonomy_id = ? AND i.name LIKE 'RAD%'", [QubitTaxonomy::INFORMATION_OBJECT_TEMPLATE_ID]);
        $check('el término RAD existe para la prueba', true, $std > 0);
        $stdBefore = $one('SELECT display_standard_id FROM information_object WHERE id = ?', [$legacy]);
        $stdPost = array_merge($fill($form($path($legacy, '/edit')), ['scopeAndContent' => 'Sin cambiar de estándar.']), [['displayStandard', (string) $std], ['displayStandardUpdateDescendants', '1']]);
        $sent = $encode($stdPost);
        $check('el POST de la prueba envía de verdad `displayStandard` y `displayStandardUpdateDescendants`', [true, true], [false !== strpos($sent, 'displayStandard='.$std.'&'), false !== strpos($sent, 'displayStandardUpdateDescendants=1')]);
        $r = $save($path($legacy, '/edit'), $stdPost);
        $check('un `displayStandard` enviado se ignora: la descripción sigue con su estándar', [302, $stdBefore], [$r['code'], $one('SELECT display_standard_id FROM information_object WHERE id = ?', [$legacy])]);

        echo "== H-12 y H-13: textos que no caben y sin caracteres visibles ==\n";
        // KAN-164: crear una unidad documental exige Folios; esta precondición los incluye para que cada caso pruebe solo lo suyo.
        $unit = static fn (string $identifier) => ['identifier' => $identifier, 'levelOfDescription' => $levelUrl('Item'), 'extentAndMedium' => '3 folios'];
        $rejectedAdd('signatura de 1025 caracteres', $unit(str_repeat('x', 1025)), 'admite como máximo 1024 caracteres');
        $rejectedAdd('título de agrupación de 1100 caracteres', ['levelOfDescription' => $levelUrl('Series'), 'title' => str_repeat('t', 1100)], 'El título admite como máximo 1024');
        $rejectedAdd('Contenido de 70 000 caracteres', $unit("L1-{$run}") + ['scopeAndContent' => str_repeat('c', 70000)], 'Este texto es demasiado largo');
        $rejectedAdd('Folios de 70 000 caracteres', ['extentAndMedium' => str_repeat('f', 70000)] + $unit("L2-{$run}"), 'Este texto es demasiado largo');
        $rejectedAdd('observación de 70 000 caracteres', $unit("L3-{$run}") + ['isadNotes[0][content]' => str_repeat('n', 70000)], 'Uno de los textos de las tablas');
        $rejectedAdd('signatura formada por un espacio de no separación', $unit("\u{00A0}"), 'solo por caracteres invisibles');
        $rejectedAdd('signatura de caracteres de ancho cero', $unit("\u{200B}\u{FEFF}"), 'solo por caracteres invisibles');
        $rejectedAdd('signatura de espacios', $unit('   '), 'Escribe la signatura');
        $rejectedAdd('título invisible en una agrupación', ['levelOfDescription' => $levelUrl('Series'), 'title' => "\u{200B}"], 'El título no puede estar formado solo por caracteres invisibles');
        $exact = "5640 (Ind. C\u{00A0}II -24 mn) {$run}";
        $r = $add($unit($exact));
        $check('una signatura válida se guarda exactamente como se escribió', [302, $exact], [$r['code'], (string) $one('SELECT identifier FROM information_object WHERE id = ?', [(int) $r['id']])]);

        echo "== H-06: Agregar nuevos niveles inferiores ==\n";
        $series = $io('Series', "PADRE-{$run}");
        $child = static fn (array $rows) => array_reduce(array_keys($rows), static function ($out, $i) use ($rows) {
            foreach ($rows[$i] as $k => $v) {
                $out["updateChildLevels[{$i}][{$k}]"] = $v;
            }

            return $out;
        }, []);
        $item = (string) $level('Item');
        $taken = "TOMADA-{$run}";
        $io('File', $taken);
        foreach ([
            'unidad sin signatura' => [[['levelOfDescription' => $item, 'title' => 'Solo título']], 'escribe la signatura de la unidad documental'],
            'signatura ya asignada' => [[['levelOfDescription' => $item, 'identifier' => $taken]], 'ya está asignada a otra unidad documental'],
            'signatura repetida entre filas' => [[['levelOfDescription' => $item, 'identifier' => "R-{$run}"], ['levelOfDescription' => (string) $level('File'), 'identifier' => "R-{$run}"]], 'fila 2: la signatura'],
            'sin nivel ni identificador' => [[['title' => 'Sin nivel']], 'escribe el identificador'],
            'solo una fecha' => [[['date' => '1810']], 'escribe el identificador'],
            'signatura invisible' => [[['levelOfDescription' => $item, 'identifier' => "\u{200B}"]], 'solo por caracteres invisibles'],
            'título que no cabe' => [[['levelOfDescription' => (string) $level('Subseries'), 'title' => str_repeat('t', 1100)]], 'admiten como máximo 1024'],
            'Fondo dentro de una Serie' => [[['levelOfDescription' => (string) $level('Fonds'), 'title' => 'Fondo hijo']], 'no puede quedar dentro'],
            'nivel que no es del archivo' => [[['levelOfDescription' => (string) $level('Collection'), 'identifier' => "C-{$run}"]], 'elige un nivel de la lista'],
            'una fila válida junto a una inválida' => [[['levelOfDescription' => $item, 'identifier' => "OK-{$run}"], ['levelOfDescription' => $item]], 'fila 2: escribe la signatura'],
        ] as $label => [$rows, $message]) {
            [$before, $total] = [$state($series), $count()];
            $r = $save($path($series, '/edit'), $fill($form($path($series, '/edit')), ['scopeAndContent' => 'No debe guardarse.'] + $child($rows)));
            $check("niveles inferiores, {$label}: se rechaza sin cambios parciales", [200, true, 0, $before], [$r['code'], false !== strpos(html_entity_decode($r['body'], ENT_QUOTES), $message), $count() - $total, $state($series)]);
        }
        // El texto escrito por el catalogador se muestra escapado en los mensajes.
        $markup = "<b id=\"x{$run}\">m</b>";
        $r = $save($path($series, '/edit'), $fill($form($path($series, '/edit')), $child([['levelOfDescription' => $item, 'identifier' => $markup], ['levelOfDescription' => $item, 'identifier' => $markup]])));
        $check('mensajes con lo escrito por el usuario: se muestra escapado', [200, false, true], [$r['code'], false !== strpos($r['body'], "<b id=\"x{$run}\">"), false !== strpos($r['body'], '&lt;b id=&quot;x'.$run)]);
        $r = $save($path($series, '/edit'), $fill($form($path($series, '/edit')), $child([
            ['levelOfDescription' => $item, 'identifier' => " HIJA-{$run} ", 'title' => 'Otro título', 'extentAndMedium' => ' 12 folios ', 'date' => 'ca. 1810'],
            ['levelOfDescription' => (string) $level('Subseries'), 'title' => "Subserie {$run}"],
        ])));
        $children = $q('SELECT io.id, io.identifier, i.title FROM information_object io JOIN information_object_i18n i ON i.id = io.id WHERE io.parent_id = ? ORDER BY io.lft', [$series]);
        foreach ($children as $c) {
            $created['io'][] = (int) $c['id'];
        }
        // Misma collation que la BD (utf8mb4_0900_ai_ci en AtoM 2.10): sin distinguir mayúsculas ni tildes; los espacios
        // finales y las letras distintas sí cuentan. La decisión dentro de un envío coincide con la de la consulta a la BD.
        $same = static fn (string $a, string $b): bool => arUnicaucaCatalogingRules::sameSignature($a, $b);
        $check('signaturas: mayúsculas no distinguen', true, $same("Ab-{$run}", "aB-{$run}"));
        $check('signaturas: tildes no distinguen (como la BD)', true, $same("Ñandú-{$run}", "nandu-{$run}"));
        $check('signaturas: espacio final distingue (NO PAD)', false, $same("Ab-{$run}", "Ab-{$run} "));
        $check('signaturas: letras distintas', false, $same("Ab-{$run}", "Ac-{$run}"));
        $check('signaturas: coinciden entre BD y comparación local', [true, true], [$same("Ñandú-{$run}", "nandu-{$run}"), (bool) $one("SELECT ? = ? COLLATE utf8mb4_0900_ai_ci", ["Ñandú-{$run}", "nandu-{$run}"])]);
        $tildeRows = arUnicaucaCatalogingRules::childRowErrors([['levelOfDescription' => $item, 'identifier' => "Ñandú-{$run}"], ['levelOfDescription' => $item, 'identifier' => "nandu-{$run}"]], null, '', 0);
        $check('signatura repetida entre filas solo por tildes/mayúsculas: se rechaza', true, 1 === count(array_filter($tildeRows, static fn ($m) => false !== strpos($m, 'fila 2: la signatura'))));
        $check('niveles inferiores válidos: se crean y la unidad toma la signatura como título', [302, [["HIJA-{$run}", "HIJA-{$run}"], [null, "Subserie {$run}"]]], [$r['code'], array_map(static fn ($c) => [$c['identifier'], $c['title']], $children)]);
        $check('niveles inferiores: la fecha textual no genera fechas normalizadas', [['ca. 1810', null, null]], $stored((int) $children[0]['id']));

        echo "== H-10: aviso de completitud ==\n";
        $bare = $io('Item', "SINFOL-{$run}");
        $view = html_entity_decode($request($path($bare))['body'], ENT_QUOTES);
        $check('ficha sin folios: aviso informativo con el nombre del formulario, sin «obligatorio» en rojo', [true, true, false], [
            false !== strpos($view, 'Para completarla según ISAD(G) falta'), 1 === preg_match('/falta:[^<]*Folios/', $view),
            1 === preg_match('/alert-danger[^>]*>.{0,600}(Extensión y medio|Extent and medium)/s', $view),
        ]);

        // Un aviso de incoherencia jerárquica no se mezcla con la completitud ni pierde su severidad.
        $incoherent = $io('Item', "INCOH-{$run}", $series);
        QubitPdo::modify('UPDATE information_object SET level_of_description_id = ? WHERE id = ?', [(int) $level('Fonds'), $incoherent]);
        $view = html_entity_decode($request($path($incoherent))['body'], ENT_QUOTES);
        $check('nivel incoherente con el superior: sigue como alerta roja, aparte del aviso de completitud', [true, true, true], [
            1 === preg_match('/alert alert-danger"[^>]*>.{0,400}no es consistente con los niveles superiores/s', $view),
            1 === preg_match('/alert alert-info"[^>]*>.{0,200}Para completarla seg/s', $view),
            1 !== preg_match('/alert alert-info"[^>]*>(?:(?!<\/div>).){0,400}no es consistente/s', $view),
        ]);

        echo "== H-13: Renombrar ==\n";
        $rename = static function (int $id, array $values) use ($request, $encode, $form, $fill, $path): array {
            $p = $path($id, '/informationobject/rename');

            return $request($p, $encode($fill($form($p, 'rename-form'), $values)));
        };
        $titleOf = static fn (int $id) => $one("SELECT title FROM information_object_i18n WHERE id = ? AND culture = 'es'", [$id]);
        $u = $io('Item', "REN-{$run}");
        $r = $rename($u, ['title' => 'Otro título']);
        $check('unidad: no se cambia el título desde Renombrar', [200, true, "REN-{$run}"], [$r['code'], false !== strpos($r['body'], 'El título de una unidad documental es su signatura'), $titleOf($u)]);
        $old = $io('Item', "HIST-{$run}", QubitInformationObject::ROOT_ID, 'Título histórico');
        $r = $rename($old, ['slug' => "historico-{$run}"]);
        $check('unidad con título histórico: cambiar solo el slug lo conserva', [302, 'Título histórico', "historico-{$run}"], [$r['code'], $titleOf($old), $slug($old)]);
        $g = $io('Series', "G-{$run}");
        $r = $rename($g, ['title' => "Serie renombrada {$run}"]);
        $check('agrupación: se renombra', [302, "Serie renombrada {$run}"], [$r['code'], $titleOf($g)]);
        foreach (['invisible' => "\u{200B}", 'de 1100 caracteres' => str_repeat('t', 1100)] as $label => $bad) {
            $r = $rename($g, ['title' => $bad]);
            $check("agrupación: título {$label} se rechaza", [200, "Serie renombrada {$run}"], [$r['code'], $titleOf($g)]);
        }

        $free = $io('Series', "LIBRE-{$run}", QubitInformationObject::ROOT_ID, "Título libre {$run}");
        $r = $save($path($free, '/edit'), $fill($form($path($free, '/edit')), ['levelOfDescription' => '', 'identifier' => "LIBRE-{$run}"]));
        $check('una descripción sin nivel conserva su título propio al editarla', [302, "Título libre {$run}"], [$r['code'], $titleOf($free)]);

        echo "== KAN-164 (Folios) integrados con las reglas de catalogación ==\n";
        $needFolios = 'Escribe los folios de la unidad documental.';
        $extentOf = static fn (int $id) => $one("SELECT extent_and_medium FROM information_object_i18n WHERE id = ? AND culture = 'es'", [$id]);
        $bare = static fn (string $identifier, string $level = 'Item') => ['identifier' => $identifier, 'levelOfDescription' => $levelUrl($level)];
        foreach (['Item' => 'simple', 'File' => 'compuesta'] as $levelName => $kind) {
            $rejectedAdd("alta de unidad {$kind} sin Folios: se rechaza con mensaje", $bare("FOL-{$kind}-{$run}", $levelName), $needFolios);
            $rejectedAdd("alta de unidad {$kind} con Folios de solo espacios: se rechaza", $bare("FOL-{$kind}-{$run}", $levelName) + ['extentAndMedium' => '   '], $needFolios);
            $rejectedAdd("alta de unidad {$kind} con Folios de espacio de no separación: se rechaza", $bare("FOL-{$kind}-{$run}", $levelName) + ['extentAndMedium' => "\u{00A0}"], 'Los folios no pueden estar formados solo por caracteres invisibles');
            $rejectedAdd("alta de unidad {$kind} con Folios de ancho cero: se rechaza", $bare("FOL-{$kind}-{$run}", $levelName) + ['extentAndMedium' => "\u{200B}\u{FEFF}"], 'Los folios no pueden estar formados solo por caracteres invisibles');
            $r = $add($bare("FOL-{$kind}-{$run}", $levelName) + ['extentAndMedium' => '  5 folios  ']);
            $check("alta de unidad {$kind} con Folios: se guarda con el valor recortado", [302, '5 folios'], [$r['code'], $extentOf((int) $r['id'])]);
        }
        $before = $count();
        $r = $add(['levelOfDescription' => $levelUrl('Series'), 'title' => "Serie sin folios {$run}"]);
        $check('las agrupaciones se siguen creando sin Folios', [302, null, $before + 1], [$r['code'], $extentOf((int) $r['id']), $count()]);
        $r = $add(['levelOfDescription' => $levelUrl('Series'), 'title' => "Serie folios invisibles {$run}", 'extentAndMedium' => "\u{200B}"]);
        $check('una agrupación con Volumen y soporte invisible no cambia de regla (se guarda)', 302, $r['code']);

        // Edición de una unidad con Folios: no se pueden vaciar (ni dejar invisibles) y la BD conserva el valor.
        $withFolios = $io('Item', "FOLED-{$run}");
        QubitPdo::modify("UPDATE information_object_i18n SET extent_and_medium = '7 folios' WHERE id = ?", [$withFolios]);
        foreach (['vacío' => ['', $needFolios], 'espacios' => ['   ', $needFolios], 'invisible' => ["\u{200B}", 'Los folios no pueden estar formados solo por caracteres invisibles']] as $label => [$value, $message]) {
            $r = $save($path($withFolios, '/edit'), $fill($form($path($withFolios, '/edit')), ['extentAndMedium' => $value]));
            $check("editar vaciando los Folios ({$label}): se rechaza y se conserva el valor", [200, true, '7 folios'], [$r['code'], false !== strpos(html_entity_decode($r['body'], ENT_QUOTES), $message), $extentOf($withFolios)]);
        }
        $r = $save($path($withFolios, '/edit'), $fill($form($path($withFolios, '/edit')), ['extentAndMedium' => '8 folios']));
        $check('editar cambiando los Folios por otro valor: se guarda', [302, '8 folios'], [$r['code'], $extentOf($withFolios)]);

        // Ficha histórica sin Folios: se edita sin inventar el dato; escribir algo invisible sí se rechaza.
        $historic = $io('Item', "FOLHIST-{$run}");
        $r = $save($path($historic, '/edit'), $fill($form($path($historic, '/edit')), ['scopeAndContent' => 'Texto editado sin folios.']));
        $check('unidad histórica sin Folios: se edita sin pedir Folios y sigue sin ellos', [302, null], [$r['code'], $extentOf($historic)]);
        $r = $save($path($historic, '/edit'), $fill($form($path($historic, '/edit')), ['extentAndMedium' => "\u{200B}"]));
        $check('unidad histórica: escribir solo caracteres invisibles en Folios se rechaza', [200, null], [$r['code'], $extentOf($historic)]);

        // Duplicar: es un alta nueva, parte de los Folios de la original y exige que los haya.
        $source = $io('Item', "FOLSRC-{$run}");
        QubitPdo::modify("UPDATE information_object_i18n SET extent_and_medium = '9 folios' WHERE id = ?", [$source]);
        $dupPath = "/index.php/informationobject/add?source={$source}";
        $dupForm = $form($dupPath);
        $r = $save($dupPath, $fill($dupForm, ['identifier' => "FOLDUP-{$run}"]));
        $check('duplicar una unidad con Folios: la copia los conserva y se guarda', [302, '9 folios'], [$r['code'], $extentOf((int) $r['id'])]);
        if (null !== $r['id']) {
            $created['io'][] = (int) $r['id'];
        }
        $r = $save($dupPath, $fill($dupForm, ['identifier' => "FOLDUP2-{$run}", 'extentAndMedium' => '']));
        $check('duplicar y vaciar los Folios: se rechaza', [200, true], [$r['code'], false !== strpos(html_entity_decode($r['body'], ENT_QUOTES), $needFolios)]);
        $dupHistoric = "/index.php/informationobject/add?source={$historic}";
        $r = $save($dupHistoric, $fill($form($dupHistoric), ['identifier' => "FOLDUP3-{$run}"]));
        $check('duplicar una ficha histórica sin Folios: es un alta nueva y los exige', [200, true], [$r['code'], false !== strpos(html_entity_decode($r['body'], ENT_QUOTES), $needFolios)]);

        // Cambio de nivel.
        $fol = $io('Series', "FOLNIV-{$run}", QubitInformationObject::ROOT_ID, "Serie con folios {$run}");
        QubitPdo::modify("UPDATE information_object_i18n SET extent_and_medium = '4 vols.' WHERE id = ?", [$fol]);
        $r = $save($path($fol, '/edit'), $fill($form($path($fol, '/edit')), ['levelOfDescription' => $levelUrl('Item'), 'identifier' => "FOLNIV-{$run}", 'extentAndMedium' => '']));
        $check('agrupación con valor que pasa a unidad y vacía el campo: se rechaza', [200, true], [$r['code'], false !== strpos(html_entity_decode($r['body'], ENT_QUOTES), $needFolios)]);
        $r = $save($path($fol, '/edit'), $fill($form($path($fol, '/edit')), ['levelOfDescription' => $levelUrl('Item'), 'identifier' => "FOLNIV-{$run}"]));
        $check('agrupación con valor que pasa a unidad conservándolo: se guarda', [302, '4 vols.'], [$r['code'], $extentOf($fol)]);

        // Agregar nuevos niveles inferiores.
        $parent = $io('Series', "FOLPAD-{$run}");
        $childPost = static fn (array $rows) => array_reduce(array_keys($rows), static function ($out, $i) use ($rows) {
            foreach ($rows[$i] as $k => $v) {
                $out["updateChildLevels[{$i}][{$k}]"] = $v;
            }

            return $out;
        }, []);
        $itemId = (string) $level('Item');
        $fileId = (string) $level('File');
        foreach (['unidad simple sin Folios' => [['levelOfDescription' => $itemId, 'identifier' => "NF1-{$run}"]], 'unidad compuesta sin Folios' => [['levelOfDescription' => $fileId, 'identifier' => "NF2-{$run}", 'extentAndMedium' => '  ']]] as $label => $rows) {
            $stateBefore = $state($parent);
            $total = $count();
            $r = $save($path($parent, '/edit'), $fill($form($path($parent, '/edit')), ['scopeAndContent' => 'No debe guardarse.'] + $childPost($rows)));
            $check("niveles inferiores, {$label}: se rechaza sin cambios parciales", [200, true, 0, $stateBefore], [$r['code'], false !== strpos(html_entity_decode($r['body'], ENT_QUOTES), 'escribe los folios de la unidad documental.'), $count() - $total, $state($parent)]);
        }
        $r = $save($path($parent, '/edit'), $fill($form($path($parent, '/edit')), $childPost([['levelOfDescription' => $itemId, 'identifier' => "NF3-{$run}", 'extentAndMedium' => "\u{200B}"]])));
        $check('niveles inferiores, Folios invisibles: se rechaza', [200, true], [$r['code'], false !== strpos(html_entity_decode($r['body'], ENT_QUOTES), 'los folios no pueden estar formados solo por caracteres invisibles')]);
        // Mismo criterio que el formulario principal: el límite de Folios es el de la columna TEXT y lo invisible solo se rechaza en unidades.
        $stateBefore = $state($parent);
        $r = $save($path($parent, '/edit'), $fill($form($path($parent, '/edit')), $childPost([['levelOfDescription' => $itemId, 'identifier' => "NG-{$run}", 'extentAndMedium' => str_repeat('f', 1100)]])));
        $kidsNow = (int) $one('SELECT COUNT(*) FROM information_object WHERE parent_id = ?', [$parent]);
        $check('niveles inferiores: Folios de 1100 caracteres (caben en la columna TEXT) se guardan', [302, 1], [$r['code'], $kidsNow]);
        foreach ($q('SELECT id FROM information_object WHERE parent_id = ?', [$parent]) as $k) {
            $created['io'][] = (int) $k['id'];
            QubitPdo::modify('DELETE FROM audit_log WHERE object_id = ?', [(int) $k['id']]);
            $o = QubitInformationObject::getById((int) $k['id']);
            $o->delete();
        }
        $r = $save($path($parent, '/edit'), $fill($form($path($parent, '/edit')), $childPost([['levelOfDescription' => $itemId, 'identifier' => "NH-{$run}", 'extentAndMedium' => str_repeat('f', 70000)]])));
        $check('niveles inferiores: Folios de 70 000 caracteres se rechazan', [200, true], [$r['code'], false !== strpos(html_entity_decode($r['body'], ENT_QUOTES), 'los folios son demasiado largos')]);
        $r = $save($path($parent, '/edit'), $fill($form($path($parent, '/edit')), $childPost([['levelOfDescription' => (string) $level('Subseries'), 'title' => "Sub invisible {$run}", 'extentAndMedium' => "\u{200B}"]])));
        $check('niveles inferiores: Folios invisibles en una agrupación no cambian de regla (se guardan)', 302, $r['code']);
        foreach ($q('SELECT id FROM information_object WHERE parent_id = ?', [$parent]) as $k) {
            QubitPdo::modify('DELETE FROM audit_log WHERE object_id = ?', [(int) $k['id']]);
            QubitInformationObject::getById((int) $k['id'])->delete();
        }
        $r = $save($path($parent, '/edit'), $fill($form($path($parent, '/edit')), $childPost([
            ['levelOfDescription' => $itemId, 'identifier' => "NU-{$run}", 'extentAndMedium' => ' 11 folios '],
            ['levelOfDescription' => $fileId, 'identifier' => "NC-{$run}", 'extentAndMedium' => '22 folios'],
            ['levelOfDescription' => (string) $level('Subseries'), 'title' => "Subserie sin folios {$run}"],
        ])));
        $kids = $q('SELECT io.id, io.identifier, i.extent_and_medium e FROM information_object io JOIN information_object_i18n i ON i.id = io.id AND i.culture = \'es\' WHERE io.parent_id = ? ORDER BY io.lft', [$parent]);
        foreach ($kids as $k) {
            $created['io'][] = (int) $k['id'];
        }
        $check('niveles inferiores: las unidades guardan sus Folios (recortados) y la agrupación se crea sin ellos', [302, [["NU-{$run}", '11 folios'], ["NC-{$run}", '22 folios'], [null, null]]], [$r['code'], array_map(static fn ($k) => [$k['identifier'], $k['e']], $kids)]);
        $check('niveles inferiores: la columna Folios existe en el formulario', true, false !== strpos($request($path($parent, '/edit'))['body'], 'name="updateChildLevels[0][extentAndMedium]"'));

        echo "== H-06: rutas que saltaban las reglas ==\n";
        foreach (['/informationobject/multiFileUpload', '/informationobject/multiFileUpdate', '/sfRadPlugin/edit', '/sfDcPlugin/edit', '/sfModsPlugin/edit', '/arDacsPlugin/edit'] as $suffix) {
            $check("ficha ISAD + {$suffix}: 404", 404, $request($path($series, $suffix))['code']);
        }
        foreach (['sfRadPlugin', 'sfDcPlugin', 'sfModsPlugin', 'arDacsPlugin'] as $module) {
            $check("alta con {$module}/edit: 404", 404, $request("/index.php/{$module}/edit")['code']);
        }
        $check('el alta y la edición normales siguen disponibles', [200, 200], [$request('/index.php/informationobject/add')['code'], $request($path($series, '/edit'))['code']]);

        echo "== H-08: Mover ==\n";
        $f1 = $io('Fonds', "F1-{$run}");
        $f2 = $io('Fonds', "F2-{$run}");
        $s1 = $io('Series', "S1-{$run}", $f1);
        $s2 = $io('Series', "S2-{$run}", $f1);
        $ss = $io('Subseries', "SS-{$run}", $s1);
        $u1 = $io('Item', "U1-{$run}", $ss);
        $move = static function (int $id, int $target) use ($request, $encode, $path, $slug): array {
            $p = $path($id, '/default/move');
            $token = preg_match('/name="_csrf_token" value="([^"]+)"/', $request($p)['body'], $m) ? $m[1] : '';

            return $request($p, $encode([['_csrf_token', $token], ['parent', QubitInformationObject::ROOT_ID == $target ? (string) QubitPdo::fetchColumn('SELECT slug FROM slug WHERE object_id = ?', [$target]) : $slug($target)]]));
        };
        foreach ([
            'un Fondo dentro de una unidad' => [$f2, $u1, 'no puede quedar dentro'],
            'un Fondo dentro de otro Fondo' => [$f2, $f1, 'no puede quedar dentro'],
            'una Serie dentro de una Subserie' => [$s2, $ss, 'no puede quedar dentro'],
            'una descripción dentro de lo que contiene' => [$s1, $ss, 'dentro de sí misma'],
        ] as $label => [$what, $target, $message]) {
            $was = $parentOf($what);
            $r = $move($what, $target);
            sleep(2);
            $check("mover {$label}: se rechaza", [200, true, $was], [$r['code'], false !== strpos(html_entity_decode($r['body'], ENT_QUOTES), $message), $parentOf($what)]);
        }
        $await = static function (int $id, int $expected) use ($parentOf): int {
            for ($i = 0; $i < 60 && $parentOf($id) !== $expected; ++$i) {
                usleep(500000);
            }

            return $parentOf($id);
        };
        $move($ss, $f1);
        $check('mover una Subserie directamente a un Fondo (nivel intermedio omitido)', $f1, $await($ss, $f1));
        $check('su descendencia se conserva', $ss, $parentOf($u1));
        $move($u1, $s2);
        $check('mover una unidad a una Serie', $s2, $await($u1, $s2));
        $drag = static fn (int $id, string $how, int $target) => $request($path($id, '/informationobject/treeViewSort').'?'.http_build_query(['move' => $how, 'target' => $path($target)]))['code'];
        $check('arrastrar un Fondo junto a una unidad (lo metería en la Serie): se rechaza', [400, QubitInformationObject::ROOT_ID], [$drag($f2, 'moveAfter', $u1), $parentOf($f2)]);
        // Cambiar de padre arrastrando dejaba parent_id y el conjunto anidado en desacuerdo: ahora se rechaza y el árbol no cambia.
        $inTree = static fn (int $id) => $q('SELECT parent_id, lft, rgt FROM information_object WHERE id = ?', [$id]);
        $dragBefore = [$inTree($u1), $inTree($s2)];
        $check('arrastrar junto a una descripción de otro padre (aunque el nivel sea compatible): se rechaza y el árbol no cambia', [400, $dragBefore], [$drag($u1, 'moveAfter', $ss), [$inTree($u1), $inTree($s2)]]);
        $check('arrastrar entre hermanos: se reordena', [200, $f1, true], [
            $drag($ss, 'moveBefore', $s1), $parentOf($ss), (int) $one('SELECT lft FROM information_object WHERE id = ?', [$ss]) < (int) $one('SELECT lft FROM information_object WHERE id = ?', [$s1]),
        ]);
        // Un nodo no puede colocarse junto a un descendiente suyo ni junto a sí mismo: el árbol no se corrompe.
        $tree = static fn (): array => $q('SELECT id, parent_id, lft, rgt FROM information_object WHERE id IN (?, ?, ?, ?)', [$f1, $ss, $s1, $u1]);
        $treeBefore = $tree();
        $check('arrastrar una descripción junto a un descendiente suyo: se rechaza y el árbol no cambia', [400, $treeBefore], [$drag($f1, 'moveAfter', $ss), $tree()]);
        $check('arrastrar una descripción junto a sí misma: se rechaza y el árbol no cambia', [400, $treeBefore], [$drag($ss, 'moveBefore', $ss), $tree()]);
        // Permisos efectivos al mover: update sobre el origen y create sobre el destino (Catalogador = grupo Editor).
        echo "== H-08: Mover con permisos efectivos ==\n";
        $pw = 'Zz'.bin2hex(random_bytes(8)).'Aa1';
        $mail = "zz-move-{$run}@unicauca.edu.co";
        $cu = new QubitUser();
        $cu->username = "zz-move-{$run}";
        $cu->email = $mail;
        $cu->save();
        $created['user'][] = (int) $cu->id;
        $cu->setPassword($pw);
        $cu->active = true;
        $cu->save();
        $ug = new QubitAclUserGroup();
        $ug->userId = $cu->id;
        $ug->groupId = QubitAclGroup::EDITOR_ID;
        $ug->save();
        $cc = curl_init();
        curl_setopt_array($cc, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 120]);
        $asCat = static function (string $p, ?string $body = null) use ($cc, $base): array {
            curl_setopt($cc, CURLOPT_URL, $base.$p);
            null === $body ? curl_setopt($cc, CURLOPT_HTTPGET, true) : curl_setopt_array($cc, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body]);
            $raw = (string) curl_exec($cc);

            return ['code' => curl_getinfo($cc, CURLINFO_HTTP_CODE), 'body' => substr($raw, curl_getinfo($cc, CURLINFO_HEADER_SIZE))];
        };
        $tok = preg_match('/name="_csrf_token" value="([^"]+)"/', $asCat('/index.php/user/login')['body'], $m) ? $m[1] : '';
        $asCat('/index.php/user/login', $encode([['_csrf_token', $tok], ['email', $mail], ['password', $pw]]));
        $catMove = static function (int $id, int $target) use ($asCat, $encode, $path, $slug): array {
            $p = $path($id, '/default/move');
            $t = preg_match('/name="_csrf_token" value="([^"]+)"/', $asCat($p)['body'], $m) ? $m[1] : '';

            return $asCat($p, $encode([['_csrf_token', $t], ['parent', $slug($target)]]));
        };
        $mf = $io('Fonds', "MF-{$run}");
        $sa = $io('Series', "MSA-{$run}", $mf);
        $sb = $io('Series', "MSB-{$run}", $mf);
        $sd = $io('Series', "MSD-{$run}", $mf);
        $ia = $io('Item', "MIA-{$run}", $sa);
        $ib = $io('Item', "MIB-{$run}", $sa);
        $ic = $io('Item', "MIC-{$run}", $sa);
        foreach ([[$ib, 'update'], [$sd, 'create']] as [$oid, $action]) {
            $perm = new QubitAclPermission();
            $perm->userId = $cu->id;
            $perm->objectId = $oid;
            $perm->action = $action;
            $perm->grantDeny = 0;
            $perm->save();
        }
        $shape = static fn (): array => $q('SELECT id, parent_id, lft, rgt FROM information_object WHERE id IN (?, ?, ?, ?, ?, ?, ?) ORDER BY id', [$mf, $sa, $sb, $sd, $ia, $ib, $ic]);
        $catMove($ia, $sb);
        $check('Catalogador mueve una unidad que puede editar a un destino donde puede crear', $sb, $await($ia, $sb));
        $before = $shape();
        $catMove($ib, $sb);
        sleep(3);
        $check('Catalogador con update denegado en el origen: no se mueve y la jerarquía no cambia', [$sa, $before], [$parentOf($ib), $shape()]);
        $catMove($ic, $sd);
        sleep(3);
        $check('Catalogador con create denegado en el destino: no se mueve y la jerarquía no cambia', [$sa, $before], [$parentOf($ic), $shape()]);
        // Renombrar: mismo criterio de permiso efectivo que Mover (el Catalogador es del grupo Editor).
        $ra = $io('Series', "RNA-{$run}", $mf, "Serie renombrable {$run}");
        $rb = $io('Series', "RNB-{$run}", $mf, "Serie protegida {$run}");
        $perm = new QubitAclPermission();
        $perm->userId = $cu->id;
        $perm->objectId = $rb;
        $perm->action = 'update';
        $perm->grantDeny = 0;
        $perm->save();
        $catRename = static function (int $id, string $title, string $newSlug) use ($asCat, $encode, $path, $ra): array {
            $t = preg_match('/name="_csrf_token" value="([^"]+)"/', $asCat($path($ra, '/informationobject/rename'))['body'], $m) ? $m[1] : '';

            return $asCat($path($id, '/informationobject/rename'), $encode([['_csrf_token', $t], ['title', $title], ['slug', $newSlug]]));
        };
        $rbSlug = $slug($rb);
        $r = $catRename($ra, "Serie renombrada por Catalogador {$run}", "rna-nuevo-{$run}");
        $check('Catalogador con update efectivo: renombra título y slug', [302, "Serie renombrada por Catalogador {$run}", "rna-nuevo-{$run}"], [$r['code'], $titleOf($ra), $slug($ra)]);
        $r = $catRename($rb, "Serie protegida CAMBIADA {$run}", "rnb-cambiado-{$run}");
        $check('Catalogador con update denegado: renombrar se rechaza y no cambian título ni slug', [true, "Serie protegida {$run}", $rbSlug], [302 !== $r['code'], $titleOf($rb), $slug($rb)]);
        $move($ib, $sb);
        $check('el administrador sigue pudiendo mover esa misma descripción', $sb, $await($ib, $sb));
    } catch (Throwable $e) {
        ++$fails;
        echo 'FAIL  excepción: '.get_class($e).': '.$e->getMessage().' @ '.$e->getLine()."\n";
    } finally {
        foreach (array_reverse($created['io']) as $id) {
            if (null !== $o = QubitInformationObject::getById($id)) {
                foreach ($o->descendants->andSelf()->orderBy('rgt') as $d) {
                    QubitPdo::modify('DELETE FROM audit_log WHERE object_id = ?', [$d->id]);
                    $d->delete();
                }
            }
        }
        foreach ($created['user'] as $id) {
            QubitPdo::modify('DELETE FROM acl_permission WHERE user_id = ?', [$id]);
            QubitPdo::modify('DELETE FROM acl_user_group WHERE user_id = ?', [$id]);
            if (null !== $o = QubitUser::getById($id)) {
                $o->delete();
            }
        }
        foreach ($created['actor'] as $id) {
            if (null !== $o = QubitActor::getById($id)) {
                $o->delete();
            }
        }
        $left = (int) $one('SELECT COUNT(*) FROM actor_i18n WHERE authorized_form_of_name LIKE ?', ["%{$run}"])
            + (int) $one('SELECT COUNT(*) FROM information_object WHERE identifier LIKE ?', ["%{$run}%"]);
        echo 0 === $left ? "limpieza: datos de prueba eliminados\n" : "WARN  limpieza: quedan {$left} filas de prueba\n";
    }

    echo 0 === $fails ? "RESULTADO: OK\n" : "RESULTADO: {$fails} FAIL\n";

    exit(0 === $fails ? 0 : 1);
})();
