<?php

/*
 * GET /sitemap.xml: sitemap de las descripciones publicadas y las páginas estáticas (arUnicaucaSitemap).
 * La ruta se registra en arUnicaucaB5PluginConfiguration. Es público: no hay security.yml y AtoM no pide sesión por defecto.
 */
class sitemapIndexAction extends sfAction
{
    public function execute($request)
    {
        $baseUrl = arUnicaucaIndexingPolicy::baseUrl($request);
        if ('' === $baseUrl) {
            $this->forward404();
        }

        $response = $this->getResponse();
        $response->setContentType('application/xml; charset=utf-8');
        // La respuesta lleva las cookies de sesión que emite el framework: no debe guardarla ninguna caché compartida
        // (CDN, proxy). La caché de una hora es la interna del XML (arUnicaucaSitemap::TTL), no la HTTP.
        $response->setHttpHeader('Cache-Control', 'private, no-store');
        // El archivo del sitemap no necesita aparecer en los resultados; los buscadores lo procesan igual.
        $response->setHttpHeader('X-Robots-Tag', 'noindex');

        return $this->renderText(arUnicaucaSitemap::xml($baseUrl));
    }
}
