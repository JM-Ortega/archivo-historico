<?php

/*
 * DEF-20 (caso UR-01): la búsqueda con un fondo inexistente en el filtro (`collection=99999999`) daba un error 500, porque
 * AtoM busca la descripción y usa su slug sin comprobar que exista. Ahora responde «Página no encontrada» (404), igual que
 * cualquier otra dirección de una descripción que no existe. Un `collection` que no es número ya lo ignora AtoM.
 *
 * Se conecta en arUnicaucaB5PluginConfiguration::initialize() al evento controller.change_action.
 */
class arUnicaucaSearchCollectionGuard
{
    public static function listen(sfEvent $event): void
    {
        if ('informationobject' !== (string) $event['module'] || 'browse' !== (string) $event['action']) {
            return;
        }

        $collection = sfContext::getInstance()->getRequest()->getGetParameter('collection');
        if (is_string($collection) && ctype_digit($collection) && null === QubitInformationObject::getById($collection)) {
            throw new sfError404Exception(sprintf('No existe la descripción %s del filtro de búsqueda.', $collection));
        }
    }
}
