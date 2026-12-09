<?php

/*
 * Política de indexación en buscadores. Una sola regla, por lista de permitidos: solo se indexan las descripciones
 * publicadas y las tres páginas estáticas públicas (inicio, Acerca de, Privacidad: STATIC_PAGES). Todo lo demás —login, edición, historial,
 * usuarios, portapapeles, búsquedas, listados, errores— lleva `<meta name="robots" content="noindex">`. Un módulo
 * nuevo queda excluido por defecto.
 *
 * La decisión se toma por módulo y acción efectivos (`$sf_context`), no por la URL: AtoM muestra el formulario de login
 * con respuesta 200 en cualquier ruta protegida y, para el layout, eso es user/login. Las descripciones, además,
 * deben estar publicadas (un borrador que ve una persona con sesión no se indexa).
 *
 * Las descripciones y las páginas estáticas llevan `<link rel="canonical">` hacia `{siteBaseUrl}/{slug}`, la misma
 * URL que publica el sitemap (arUnicaucaSitemap), de modo que `/index.php/{slug}`, `/{slug}` y los formatos
 * alternos (`;isad`, `;dc`…) se consolidan en una sola. No se toca `no_script_name` ni `robots.txt`.
 *
 * El dominio sale del ajuste `siteBaseUrl` de AtoM (Administración > Configuración); si falta o es una dirección local, de la propia petición.
 * El layout lo invoca con `arUnicaucaIndexingPolicy::headTags()` (templates/_layout_start_webpack.php).
 */
class arUnicaucaIndexingPolicy
{
    // Módulos que despacha la ruta `/:slug[;plantilla]` para mostrar una descripción, según el estándar elegido.
    // Las únicas páginas estáticas públicas e indexables: Inicio, Acerca de y Privacidad. Una página estática nueva que cree
    // un administrador queda en noindex y fuera del sitemap hasta que se añada aquí (decisión consciente, no accidental).
    public const STATIC_PAGES = ['home', 'about', 'privacy'];

    public const DESCRIPTION_MODULES = ['sfIsadPlugin', 'sfRadPlugin', 'arDacsPlugin', 'sfDcPlugin', 'sfModsPlugin', 'sfEadPlugin'];

    /**
     * Decisión para una página.
     *
     * @param ?bool $published true/false si la descripción está publicada o no; null si no se pudo determinar
     *
     * @return array{index: bool, path: ?string} `path` es la ruta canónica (sin dominio) cuando se indexa
     */
    public static function decide(string $module, string $action, ?string $slug, ?bool $published = null): array
    {
        $noindex = ['index' => false, 'path' => null];
        if (!is_string($slug) || '' === $slug) {
            return $noindex;
        }

        if ('index' === $action && in_array($module, self::DESCRIPTION_MODULES, true)) {
            return true === $published ? ['index' => true, 'path' => '/'.$slug] : $noindex;
        }

        if ('staticpage' === $module && in_array($action, ['index', 'home'], true) && in_array($slug, self::STATIC_PAGES, true)) {
            // La portada es `/`; `/home` es la misma página.
            return ['index' => true, 'path' => ('home' === $action || 'home' === $slug) ? '/' : '/'.$slug];
        }

        return $noindex;
    }

    /**
     * Etiquetas del <head>. Cadena vacía cuando se indexa pero no hay dominio con el que formar el canonical.
     */
    public static function tags(array $decision, string $baseUrl): string
    {
        if (!$decision['index']) {
            return '<meta name="robots" content="noindex">';
        }
        if ('' === $baseUrl) {
            return '';
        }

        return '<link rel="canonical" href="'.htmlspecialchars($baseUrl.$decision['path'], ENT_QUOTES, 'UTF-8').'">';
    }

    /**
     * Etiquetas para la página actual. Usa el contexto global, no `$sf_context`: en las plantillas ese objeto llega
     * envuelto por el escapador de salida y no es un sfContext. Ante cualquier error responde `noindex` (nunca rompe la
     * página ni la deja indexable por accidente).
     */
    public static function headTags(): string
    {
        try {
            $context = sfContext::getInstance();
            $request = $context->getRequest();
            $route = $request->getAttribute('sf_route');
            $resource = (is_object($route) && isset($route->resource)) ? $route->resource : null;
            $slug = $request->getParameter('slug');

            $published = null;
            if ($resource instanceof QubitInformationObject) {
                $status = $resource->getStatus(['typeId' => QubitTerm::STATUS_TYPE_PUBLICATION_ID]);
                $published = isset($status) && QubitTerm::PUBLICATION_STATUS_PUBLISHED_ID == $status->statusId;
            }

            $decision = self::decide(
                (string) $context->getModuleName(),
                (string) $context->getActionName(),
                is_string($slug) ? $slug : null,
                $published
            );

            return self::tags($decision, $decision['index'] ? self::baseUrl($request) : '');
        } catch (Throwable $e) {
            return self::tags(['index' => false, 'path' => null], '');
        }
    }

    /**
     * Dominio base sin barra final (esquema, host y puerto): el ajuste `siteBaseUrl`; si falta, no es válido o apunta a
     * una dirección local (localhost, 127.x.x.x, ::1, *.localhost), el de la propia petición. Así en desarrollo los
     * enlaces del sitemap y los canonical son los que de verdad responden (con su puerto) sin cambiar ningún ajuste.
     */
    public static function baseUrl(?sfWebRequest $request = null): string
    {
        $setting = QubitSetting::getByName('siteBaseUrl');
        $configured = isset($setting) ? (string) $setting->getValue(['sourceCulture' => true]) : '';

        return self::normalizeBaseUrl($configured, null !== $request ? $request->getUriPrefix() : '');
    }

    /**
     * Lógica pura de baseUrl().
     */
    public static function normalizeBaseUrl(string $configured, string $requestPrefix = ''): string
    {
        $configured = self::origin($configured);
        $request = self::origin($requestPrefix);

        if ('' !== $configured && !self::isLocalOrigin($configured)) {
            return $configured;
        }

        return '' !== $request ? $request : $configured;
    }

    // `esquema://host[:puerto]` en minúsculas, sin ruta, parámetros ni credenciales; cadena vacía si no es una URL http(s) válida.
    private static function origin(string $url): string
    {
        $pattern = '#^(https?)://((?:\[[0-9a-f:.]+\]|[a-z0-9]([a-z0-9._-]*[a-z0-9])?)(?::[0-9]{1,5})?)(?:[/?\#]|$)#i';

        return 1 === preg_match($pattern, trim($url), $m) ? strtolower($m[1].'://'.$m[2]) : '';
    }

    private static function isLocalOrigin(string $origin): bool
    {
        $host = preg_replace('#^https?://|:[0-9]+$#', '', $origin);

        return in_array($host, ['localhost', '[::1]', '0.0.0.0'], true)
            || str_ends_with($host, '.localhost')
            || 1 === preg_match('#^127(\.[0-9]{1,3}){3}$#', $host);
    }
}
