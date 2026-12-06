<?php

/*
 * KAN-173: direcciones que creaban o editaban descripciones sin pasar por las reglas de catalogación. Responden 404.
 *
 *  - informationobject/multiFileUpload y multiFileUpdate («Importar objetos digitales», sin enlace desde OCULTO-031):
 *    creaban una descripción por fichero sin signatura, con cualquier nivel de AtoM y sin la regla de título.
 *  - El formulario de otro estándar (RAD, Dublin Core, MODS, DACS) pedido para una descripción que no usa ese estándar, o
 *    para crear una nueva. Una descripción que sí lo tiene asignado (o lo hereda del valor por defecto de la instalación) se
 *    sigue editando con su formulario nativo.
 *
 * Se conecta en arUnicaucaB5PluginConfiguration::initialize() al evento controller.change_action.
 */
class arUnicaucaCatalogingRoutesGuard
{
    private const BLOCKED = [
        'informationobject' => ['multiFileUpload', 'multiFileUpdate'],
    ];

    private const OTHER_STANDARDS = ['sfRadPlugin', 'sfDcPlugin', 'sfModsPlugin', 'arDacsPlugin'];

    public static function listen(sfEvent $event): void
    {
        $module = (string) $event['module'];
        $action = (string) $event['action'];

        if (self::isBlocked($module, $action, sfContext::getInstance()->getRequest())) {
            throw new sfError404Exception(sprintf('Ruta de catalogación no disponible (%s/%s).', $module, $action));
        }
    }

    public static function isBlocked(string $module, string $action, $request): bool
    {
        if (in_array($action, self::BLOCKED[$module] ?? [], true)) {
            return true;
        }
        if ('edit' !== $action || !in_array($module, self::OTHER_STANDARDS, true)) {
            return false;
        }

        $route = $request->getAttribute('sf_route');
        $resource = is_object($route) && isset($route->resource) ? $route->resource : null;

        return self::standardModule($resource instanceof QubitInformationObject ? (int) $resource->id : null) !== $module;
    }

    /** Módulo del estándar de una descripción (el asignado o el de la instalación), como lo resuelve QubitMetadataRoute. */
    private static function standardModule(?int $id): ?string
    {
        $code = false;
        if (null !== $id) {
            $code = QubitPdo::fetchColumn(
                'SELECT t.code FROM information_object io JOIN term t ON t.id = io.display_standard_id WHERE io.id = ? AND t.taxonomy_id = ?',
                [$id, QubitTaxonomy::INFORMATION_OBJECT_TEMPLATE_ID]
            );
        }
        if (false === $code) {
            $code = QubitPdo::fetchColumn(
                'SELECT i.value FROM setting s JOIN setting_i18n i ON i.id = s.id WHERE s.scope = ? AND s.name = ?',
                ['default_template', 'informationobject']
            );
        }

        return QubitMetadataRoute::$METADATA_PLUGINS[(string) $code] ?? null;
    }
}
