<?php

/*
 * Derived from the official theme skeleton https://github.com/artefactual-labs/arThemeB5Plugin
 * (commit 32743ffc5b008f09abea71f004e139174c1e8194), adapted for the Archivo Histórico project
 * (AtoM 2.10.2). Original notice follows.
 *
 * This file is part of the Access to Memory (AtoM) software.
 *
 * Access to Memory (AtoM) is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Access to Memory (AtoM) is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Access to Memory (AtoM).  If not, see <http://www.gnu.org/licenses/>.
 */

require_once sfConfig::get('sf_plugins_dir')
    .'/arDominionB5Plugin/config/arDominionB5PluginConfiguration.class.php';

require_once __DIR__.'/../lib/arUnicaucaSearchInput.class.php';
require_once __DIR__.'/../lib/arUnicaucaTreeCounts.class.php'; // KAN-139
// Las clases de lib/ que usa una vista se cargan explícitamente: en prod el autoload de AtoM no las encuentra.
require_once __DIR__.'/../lib/arUnicaucaPlacesBrowser.class.php';
require_once __DIR__.'/../lib/arUnicaucaResultHighlight.class.php'; // KAN-138
require_once __DIR__.'/../lib/arUnicaucaResultPath.class.php'; // KAN-138
require_once __DIR__.'/../lib/arUnicaucaCatalogingRules.class.php'; // KAN-173
require_once __DIR__.'/../lib/arUnicaucaCatalogingRoutesGuard.class.php'; // KAN-173
require_once __DIR__.'/../lib/arUnicaucaSearchCollectionGuard.class.php'; // DEF-20
require_once __DIR__.'/../lib/arUnicaucaIndexingPolicy.class.php'; // canonical y noindex
require_once __DIR__.'/../lib/arUnicaucaSitemap.class.php'; // /sitemap.xml

class arUnicaucaB5PluginConfiguration extends arDominionB5PluginConfiguration
{
    public static $summary = 'Theme of the Centro de investigaciones históricas Jose Maria Llorente. Bootstrap 5 theme, extension of arDominionB5Plugin without modifications.';
    public static $version = '0.0.1';

    public function initialize()
    {
        parent::initialize();

        // KAN-98/KAN-99: normaliza los parámetros de búsqueda antes de que Symfony construya el request, de modo que
        // la caja básica, el panel avanzado y cualquier enlace directo pasan por la misma regla sin tocar sus templates.
        if ('cli' !== PHP_SAPI && !empty($_GET)) {
            $path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
            $_GET = arUnicaucaSearchInput::sanitize($_GET, arUnicaucaSearchInput::isSearchRoute($path));
        }

        // Add this plugin templates before arDominionB5Plugin
        sfConfig::set('sf_decorator_dirs', array_merge(
            [$this->rootDir.'/templates'],
            sfConfig::get('sf_decorator_dirs')
        ));

        // Move this plugin to the top to allow overwriting
        // controllers and views from other plugin modules.
        $plugins = $this->configuration->getPlugins();
        if (false !== $key = array_search($this->name, $plugins)) {
            unset($plugins[$key]);
        }
        $this->configuration->setPlugins(array_merge([$this->name], $plugins));
        // OCULTO-008 y OCULTO-014: bloquea con 404 las páginas de registros de autoridad e instituciones archivísticas
        // (arUnicaucaAuthorityRecordsGuard). Sin esta línea el bloqueo no se activa.
        $this->dispatcher->connect('controller.change_action', ['arUnicaucaAuthorityRecordsGuard', 'listen']);
        // KAN-173: rutas que creaban o editaban descripciones sin las reglas de catalogación (arUnicaucaCatalogingRoutesGuard).
        $this->dispatcher->connect('controller.change_action', ['arUnicaucaCatalogingRoutesGuard', 'listen']);
        // DEF-20: la búsqueda filtrada por un fondo inexistente responde 404 en vez de un error 500.
        $this->dispatcher->connect('controller.change_action', ['arUnicaucaSearchCollectionGuard', 'listen']);

        // Sitemap dinámico: módulo `sitemap` (de este plugin) y la ruta /sitemap.xml, antes de las rutas de descripciones.
        $enabledModules = sfConfig::get('sf_enabled_modules');
        $enabledModules[] = 'sitemap';
        sfConfig::set('sf_enabled_modules', $enabledModules);
        $this->dispatcher->connect('routing.load_configuration', [$this, 'routingLoadConfiguration']);
    }

    public function routingLoadConfiguration(sfEvent $event)
    {
        $event->getSubject()->prependRoute('arUnicauca_sitemap', new sfRequestRoute(
            '/sitemap.xml',
            ['module' => 'sitemap', 'action' => 'index'],
            ['sf_method' => ['get', 'head']]
        ));
    }
}
