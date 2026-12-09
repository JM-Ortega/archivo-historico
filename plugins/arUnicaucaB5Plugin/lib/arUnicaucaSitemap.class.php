<?php

/*
 * Sitemap XML dinámico (`/sitemap.xml`, ver arUnicaucaB5PluginConfiguration y modules/sitemap).
 *
 * Contenido: las descripciones publicadas, con la consulta y la clase de URL nativas de AtoM
 * (SitemapInformationObjectSet), y solo tres páginas estáticas (inicio como `/`, Acerca de, Privacidad). No usa
 * SitemapActorSet: los registros de autoridad responden 404 en este sitio (arUnicaucaAuthorityRecordsGuard), y los
 * borradores no entran porque la consulta nativa solo trae las publicadas. Las URL son `{siteBaseUrl}/{slug}`, igual
 * que el canonical de arUnicaucaIndexingPolicy.
 *
 * Caché: el XML se guarda una hora en el directorio de caché de Symfony (`symfony cc` y cada publicación lo vacían,
 * y se regenera en la siguiente petición). La escritura es atómica (archivo temporal + rename) y, si otro proceso está
 * regenerando, se sirve la copia vencida en vez de repetir la consulta. Si el directorio no es escribible, se sirve el
 * XML recién generado sin guardarlo. Un archivo incompleto (sin `</urlset>`) se descarta.
 *
 * Esta caché es solo del servidor: la respuesta HTTP se envía con `Cache-Control: private, no-store` (lleva cookies de
 * sesión), así que ni Cloudflare ni los clientes la guardan.
 *
 * Un sitemap admite hasta 50.000 URL y 50 MB sin comprimir; hoy son unas 7.500 y menos de 1 MB.
 */
class arUnicaucaSitemap
{
    public const TTL = 3600;

    private const HEADER = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
    private const FOOTER = '</urlset>'."\n";

    /**
     * XML del sitemap, de la caché si está vigente.
     *
     * @param ?callable $builder fn(string $baseUrl): string; solo para pruebas (por defecto, build())
     */
    public static function xml(string $baseUrl, ?string $dir = null, ?callable $builder = null, ?int $now = null): string
    {
        $dir = $dir ?? sfConfig::get('sf_cache_dir');
        $builder = $builder ?? [self::class, 'build'];
        $now = $now ?? time();
        $file = rtrim($dir, '/').'/arUnicaucaSitemap-'.substr(sha1($baseUrl), 0, 12).'.xml';

        if (null !== $fresh = self::read($file, $now, true)) {
            return $fresh;
        }

        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $lock = @fopen($file.'.lock', 'c');
        if (false !== $lock && !flock($lock, LOCK_EX | LOCK_NB)) {
            // Otro proceso regenera: se sirve la copia vencida si existe; si no, se espera su resultado.
            if (null !== $stale = self::read($file, $now, false)) {
                fclose($lock);

                return $stale;
            }
            flock($lock, LOCK_EX);
            if (null !== $fresh = self::read($file, $now, true)) {
                fclose($lock);

                return $fresh;
            }
        }

        try {
            $xml = $builder($baseUrl);
            self::write($file, $xml);
        } finally {
            if (false !== $lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }

        return $xml;
    }

    /**
     * Genera el XML desde la base de datos.
     */
    public static function build(string $baseUrl): string
    {
        $parts = [self::HEADER];

        // Solo Inicio, Acerca de y Privacidad (arUnicaucaIndexingPolicy::STATIC_PAGES). La portada es `/`: `/home` sería un duplicado.
        $conn = Propel::getConnection();
        $slugs = arUnicaucaIndexingPolicy::STATIC_PAGES;
        $statement = $conn->prepare('SELECT S.slug, O.updated_at FROM static_page ST JOIN object O ON ST.id = O.id JOIN slug S ON S.object_id = ST.id WHERE S.slug IN ('.implode(',', array_fill(0, count($slugs), '?')).') ORDER BY ST.id');
        $statement->execute($slugs);
        while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
            $loc = $baseUrl.('home' === $row['slug'] ? '/' : '/'.$row['slug']);
            $parts[] = '<url><loc>'.htmlspecialchars($loc, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</loc>'
                .(empty($row['updated_at']) ? '' : '<lastmod>'.date('Y-m-d', strtotime($row['updated_at'])).'</lastmod>')
                .'<changefreq>monthly</changefreq></url>'."\n";
        }

        // Descripciones publicadas (consulta nativa: estado «Publicado» y sin la raíz).
        $config = [];
        $set = new SitemapInformationObjectSet();
        $set->setConfig($config);
        $set->init();
        foreach ($set as $item) {
            $parts[] = $item->getUrl($baseUrl, false)."\n";
        }

        $parts[] = self::FOOTER;

        return implode('', $parts);
    }

    private static function read(string $file, int $now, bool $onlyFresh): ?string
    {
        $mtime = @filemtime($file);
        if (false === $mtime || ($onlyFresh && ($now - $mtime >= self::TTL || $now < $mtime))) {
            return null;
        }
        $xml = @file_get_contents($file);

        return (false !== $xml && str_ends_with($xml, self::FOOTER)) ? $xml : null;
    }

    private static function write(string $file, string $xml): void
    {
        $temp = @tempnam(dirname($file), 'sitemap-');
        if (false === $temp) {
            return;
        }
        if (false === @file_put_contents($temp, $xml) || !@chmod($temp, 0640) || !@rename($temp, $file)) {
            @unlink($temp);
        }
    }
}
