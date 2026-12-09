<?php

/*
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

/**
 * Override de apps/qubit/modules/informationobject/actions/treeViewSortAction.class.php (AtoM 2.10.2); copia, no subclase.
 * arUnicaucaB5Plugin (KAN-173): arrastrar una descripción junto a otra de OTRO padre dejaba el árbol incoherente (el ORM
 * mueve el conjunto anidado pero no parent_id) y esquivaba las reglas de niveles; solo se admite reordenar entre hermanas,
 * nunca junto a sí misma ni a un descendiente. Cambiar de padre es «Mover».
 */
class InformationObjectTreeViewSortAction extends sfAction
{
    public function execute($request)
    {
        $this->resource = $this->getRoute()->resource;

        // Check parameter
        if (!in_array($request->move, ['moveAfter', 'moveBefore'])) {
            $this->forward404();
        }

        // Check permissions and make sure that the user is not playing with
        // the root object, we do not want to sort that one
        if (
            QubitInformationObject::ROOT_ID == $this->resource->id
            || !QubitAcl::check($this->resource, 'update')
        ) {
            QubitAcl::forwardUnauthorized();
        }

        // This is the object reference that it will be used for sorting
        // The object dragged in the treeview will be put before or after this one
        $params = $this->context->routing->parse(Qubit::pathInfo($request->target));

        // Make sure the object exists
        if (!isset($params['_sf_route'])) {
            $this->forward404();
        }
        $target = $params['_sf_route']->resource;

        // arUnicaucaB5Plugin
        if (!$target instanceof QubitInformationObject || !isset($target->parent)) {
            $this->forward404();
        }
        // Ni junto a sí misma ni junto a un descendiente suyo: el árbol anidado quedaría corrupto (los niveles sin nivel o las
        // unidades admiten cualquier padre, así que la regla de niveles no basta).
        if ($target->lft >= $this->resource->lft && $target->rgt <= $this->resource->rgt) {
            $this->response->setStatusCode(400);

            return $this->renderText('Una descripción no se puede colocar junto a sí misma ni a lo que contiene.');
        }
        // moveToPrevSiblingOf/moveToNextSiblingOf del ORM solo reordenan lft/rgt: no actualizan parent_id. Con otro padre el
        // árbol quedaría incoherente (parent_id dice una cosa y el conjunto anidado otra), así que arrastrar solo reordena
        // entre hermanas; cambiar de padre es «Mover» (con las reglas de niveles).
        if ($target->parentId != $this->resource->parentId) {
            $this->response->setStatusCode(400);

            return $this->renderText('Arrastrar solo reordena entre descripciones del mismo nivel jerárquico. Para cambiar de padre usa «Mover».');
        }

        // Go! This operation is delegated to the ORM
        // It could take a long time if the tree is very big
        switch ($request->move) {
            case 'moveAfter':
                $this->resource->moveToNextSiblingOf($target);
                echo 'after';

                break;

            case 'moveBefore':
                $this->resource->moveToPrevSiblingOf($target);
                echo 'before';

                break;
        }

        return sfView::NONE;
    }
}
