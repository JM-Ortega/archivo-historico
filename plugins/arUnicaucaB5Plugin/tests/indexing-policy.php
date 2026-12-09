<?php

/*
 * Casos de arUnicaucaIndexingPolicy (decisión, etiquetas) y de la caché de arUnicaucaSitemap (TTL, escritura
 * atómica, regeneración tras limpiar la caché). Lógica pura: no requiere sesión ni base de datos.
 * Se ejecuta con tests/test-indexing.sh.
 */
require_once __DIR__.'/../lib/arUnicaucaIndexingPolicy.class.php';
require_once __DIR__.'/../lib/arUnicaucaSitemap.class.php';

$fail = 0;
$check = function (string $name, $expected, $actual) use (&$fail) {
    $ok = $expected === $actual;
    echo ($ok ? '  ok   ' : '  FAIL ').$name.($ok ? '' : ' -> esperado '.var_export($expected, true).', obtenido '.var_export($actual, true))."\n";
    $fail += $ok ? 0 : 1;
};
$d = ['arUnicaucaIndexingPolicy', 'decide'];
$yes = fn (string $path) => ['index' => true, 'path' => $path];
$no = ['index' => false, 'path' => null];

echo "Decisión: descripciones\n";
$check('ficha publicada (ISAD)', $yes('/3255-ind-p-i-1-v'), $d('sfIsadPlugin', 'index', '3255-ind-p-i-1-v', true));
foreach (['sfRadPlugin', 'arDacsPlugin', 'sfDcPlugin', 'sfModsPlugin'] as $module) {
    $check("formato alterno $module → mismo canonical", $yes('/x'), $d($module, 'index', 'x', true));
}
$check('borrador', $no, $d('sfIsadPlugin', 'index', 'x', false));
$check('estado desconocido', $no, $d('sfIsadPlugin', 'index', 'x', null));
$check('sin slug', $no, $d('sfIsadPlugin', 'index', null, true));
$check('slug vacío', $no, $d('sfIsadPlugin', 'index', '', true));
$check('edición de una ficha publicada', $no, $d('sfIsadPlugin', 'edit', 'x', true));
$check('módulo de descripciones con otra acción', $no, $d('sfIsadPlugin', 'delete', 'x', true));

echo "Decisión: páginas estáticas\n";
$check('Acerca de', $yes('/about'), $d('staticpage', 'index', 'about'));
$check('Privacidad', $yes('/privacy'), $d('staticpage', 'index', 'privacy'));
$check('portada (acción home)', $yes('/'), $d('staticpage', 'home', 'home'));
$check('/home es la portada', $yes('/'), $d('staticpage', 'index', 'home'));
$check('edición de una página estática', $no, $d('staticpage', 'edit', 'about'));
$check('otra página estática (creada por un administrador) no se indexa', $no, $d('staticpage', 'index', 'otra-pagina'));
$check('acción home con un slug que no es la portada', $no, $d('staticpage', 'home', 'otra-pagina'));
$check('solo Inicio, Acerca de y Privacidad', ['home', 'about', 'privacy'], arUnicaucaIndexingPolicy::STATIC_PAGES);

echo "Decisión: todo lo demás es noindex\n";
foreach ([['user', 'login'], ['user', 'index'], ['search', 'descriptionUpdates'], ['clipboard', 'view'], ['informationobject', 'browse'],
    ['taxonomy', 'index'], ['term', 'index'], ['jobs', 'browse'], ['settings', 'global'], ['default', 'error404'], ['sitemap', 'index']] as [$module, $action]) {
    $check("$module/$action (con slug)", $no, $d($module, $action, 'x', true));
}

echo "Dominio base (siteBaseUrl, dominios locales y puertos)\n";
$n = ['arUnicaucaIndexingPolicy', 'normalizeBaseUrl'];
$prod = 'https://archivo.colectivohistorica.org';
$check('dominio real configurado', $prod, $n($prod, 'http://localhost:8080'));
$check('barra final y ruta se descartan', $prod, $n($prod.'/index.php/', ''));
$check('esquema y host en minúsculas', 'https://archivo.example.org', $n('HTTPS://Archivo.Example.ORG', ''));
$check('puerto de un dominio real se conserva', 'https://example.org:8443', $n('https://example.org:8443/', ''));
$check('127.0.0.1 configurado: manda la petición (con su puerto)', 'http://localhost:8080', $n('http://127.0.0.1', 'http://localhost:8080'));
$check('localhost:8080 configurado: manda la petición', 'http://127.0.0.1:8081', $n('http://localhost:8080', 'http://127.0.0.1:8081'));
$check('subdominio *.localhost configurado', 'http://archivo.localhost:8081', $n('http://x.localhost:3000', 'http://archivo.localhost:8081'));
$check('sin ajuste: la petición', 'http://archivo.localhost:8081', $n('', 'http://archivo.localhost:8081'));
$check('ajuste sin esquema (inválido): la petición', 'http://localhost:8080', $n('archivo.example.org', 'http://localhost:8080'));
$check('ajuste con otro esquema (inválido): la petición', 'http://localhost:8080', $n('ftp://example.org', 'http://localhost:8080'));
$check('ajuste con credenciales (inválido): la petición', 'http://localhost:8080', $n('https://user:clave@example.org', 'http://localhost:8080'));
$check('IPv6 local con puerto', 'http://[::1]:8080', $n('', 'http://[::1]:8080'));
$check('local configurado y sin petición (consola): el ajuste', 'http://127.0.0.1', $n('http://127.0.0.1/', ''));
$check('127.0.0.1.example.org no es local', 'http://127.0.0.1.example.org', $n('http://127.0.0.1.example.org', 'http://localhost:8080'));
$check('localhost.example.org no es local', 'https://localhost.example.org', $n('https://localhost.example.org', 'http://localhost:8080'));
$check('nada utilizable', '', $n('', ''));

echo "Etiquetas\n";
$t = ['arUnicaucaIndexingPolicy', 'tags'];
$check('noindex', '<meta name="robots" content="noindex">', $t($no, 'https://a.example'));
$check('noindex sin dominio', '<meta name="robots" content="noindex">', $t($no, ''));
$check('canonical', '<link rel="canonical" href="https://a.example/x">', $t($yes('/x'), 'https://a.example'));
$check('canonical de la portada', '<link rel="canonical" href="https://a.example/">', $t($yes('/'), 'https://a.example'));
$check('canonical escapado', '<link rel="canonical" href="https://a.example/x&quot;&gt;">', $t($yes('/x">'), 'https://a.example'));
$check('indexable sin dominio: ninguna etiqueta', '', $t($yes('/x'), ''));

echo "Caché del sitemap\n";
$xmlOf = fn (string $label) => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n<url><loc>$label</loc></url>\n</urlset>\n";
$calls = 0;
$builder = function (string $base) use (&$calls, $xmlOf) {
    ++$calls;

    return $xmlOf($base.'#'.$calls);
};
$root = sys_get_temp_dir().'/sitemap-test-'.getmypid();
$cleanup = function (string $dir) use (&$cleanup) {
    if (is_dir($dir)) {
        foreach (array_diff(scandir($dir), ['.', '..']) as $f) {
            is_dir("$dir/$f") ? $cleanup("$dir/$f") : @unlink("$dir/$f");
        }
        @rmdir($dir);
    }
};
$cleanup($root);
$x = ['arUnicaucaSitemap', 'xml'];
$T = arUnicaucaSitemap::TTL;
$now = time(); // la antigüedad se compara con el mtime real del archivo

$first = $x('https://a.example', $root, $builder, $now);
$check('primera petición genera', 1, $calls);
$files = array_values(array_diff(scandir($root), ['.', '..']));
$check('un archivo de caché + su bloqueo, sin temporales', 2, count($files));
$check('misma respuesta dentro del TTL', $first, $x('https://a.example', $root, $builder, $now + 10));
$check('no vuelve a generar dentro del TTL', 1, $calls);
$x('https://a.example', $root, $builder, $now + $T - 1);
$check('sigue vigente a TTL-1 s', 1, $calls);
$cacheFile = $root.'/'.array_values(array_filter($files, fn ($f) => str_ends_with($f, '.xml')))[0];
touch($cacheFile, $now);
$x('https://a.example', $root, $builder, $now + $T);
$check('se regenera al cumplir el TTL', 2, $calls);
touch($cacheFile, $now + $T); // el reloj de la prueba es el inyectado, no el real
$x('https://a.example', $root, $builder, $now + $T + 5);
$check('y queda vigente otra vez', 2, $calls);
$x('https://b.example', $root, $builder, $now + $T + 5);
$check('otro dominio base usa otro archivo', 3, $calls);

$cleanup($root);
$again = $x('https://a.example', $root, $builder, $now);
$check('tras limpiar la caché (symfony cc) se regenera y recrea el directorio', 4, $calls);
$check('contenido regenerado', $xmlOf('https://a.example#4'), $again);

file_put_contents($cacheFile = $root.'/'.array_values(array_filter(scandir($root), fn ($f) => str_ends_with($f, '.xml')))[0], substr($xmlOf('x'), 0, 80));
touch($cacheFile, $now);
$x('https://a.example', $root, $builder, $now + 1);
$check('archivo incompleto se descarta y se regenera', 5, $calls);

echo "Bloqueo y errores\n";
touch($cacheFile, $now - 10 * $T);
$lockHandle = fopen($cacheFile.'.lock', 'c');
flock($lockHandle, LOCK_EX);
$before = $calls;
$served = $x('https://a.example', $root, $builder, $now);
$check('si otro proceso regenera, se sirve la copia vencida', $before, $calls);
$check('la copia vencida es la guardada', file_get_contents($cacheFile), $served);
flock($lockHandle, LOCK_UN);
fclose($lockHandle);

$boom = function () { throw new RuntimeException('base de datos caída'); };
$threw = false;
try {
    $x('https://a.example', $root, $boom, $now);
} catch (RuntimeException $e) {
    $threw = true;
}
$check('un error al generar se propaga (500), sin dejar basura', true, $threw && 0 === count(glob($root.'/sitemap-*')));
$x('https://a.example', $root, $builder, $now);
$check('y el bloqueo queda libre para la siguiente petición', $before + 1, $calls);

$blocker = tempnam(sys_get_temp_dir(), 'sitemap-file-');
$res = $x('https://a.example', $blocker.'/no/se/puede', $builder, $now);
$check('directorio no escribible: sirve el XML sin guardarlo', $xmlOf('https://a.example#'.$calls), $res);
unlink($blocker);

$cleanup($root);
echo "\n".($fail ? "FALLARON $fail caso(s)\n" : "OK\n");
exit($fail ? 1 : 0);
