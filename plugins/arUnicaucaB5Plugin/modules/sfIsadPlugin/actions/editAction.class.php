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
 * Information Object - editIsad.
 *
 * Override de plugins/sfIsadPlugin/modules/sfIsadPlugin/actions/editAction.class.php (AtoM 2.10.2) para el formulario de
 * catalogación de arUnicaucaB5Plugin. Symfony carga la action por nombre de clase (sfIsadPluginEditAction) desde el primer
 * plugin que aporta el fichero, así que es una COPIA de la clase upstream, no una subclase: revisarla al actualizar AtoM.
 * Diferencias con upstream, todas marcadas "arUnicaucaB5Plugin":
 *   - campos `remitentes` y `destinatarios` (arUnicaucaCatalogingRoleEvents);
 *   - opciones de levelOfDescription limitadas a Fondo, Sección, Serie, Subserie y Unidad documental compuesta y simple
 *     (OCULTO-051) y mapa nivel → perfil de presentación (arUnicaucaCatalogingLevels);
 *   - si el POST no es válido, los selects conservan lo enviado (arUnicaucaCatalogingResubmit);
 *   - en un alta, cascada "Pertenece a" (Fondo → Sección → Serie → Subserie) que fija el `parent` nativo, validado con
 *     arUnicaucaCatalogingContext::chosenParent() y con la regla de niveles parentForLevel() (processForm).
 *
 * @author     Peter Van Garderen <peter@artefactual.com>
 * @author     Jesús García Crespo <correo@sevein.com>
 */
class sfIsadPluginEditAction extends InformationObjectEditAction
{
    // Arrays not allowed in class constants
    public static $NAMES = [
        'accessConditions',
        'accruals',
        'acquisition',
        'appraisal',
        'archivalHistory',
        'arrangement',
        'creators',
        'descriptionDetail',
        'descriptionIdentifier',
        'extentAndMedium',
        'findingAids',
        'identifier',
        'institutionResponsibleIdentifier',
        'language',
        'languageNotes',
        'languageOfDescription',
        'levelOfDescription',
        'locationOfCopies',
        'locationOfOriginals',
        'nameAccessPoints',
        'genreAccessPoints',
        'physicalCharacteristics',
        'placeAccessPoints',
        'relatedUnitsOfDescription',
        'relatedMaterialDescriptions',
        'repository',
        'reproductionConditions',
        'revisionHistory',
        'rules',
        'scopeAndContent',
        'scriptOfDescription',
        'script',
        'sources',
        'subjectAccessPoints',
        'descriptionStatus',
        'displayStandard',
        'displayStandardUpdateDescendants',
        'title',
        // arUnicaucaB5Plugin
        'remitentes',
        'destinatarios',
    ];

    // arUnicaucaB5Plugin: campo → ['type' => QubitTerm, 'events' => QubitEvent[]], leídos antes de procesar el POST
    protected $roleEvents = [];

    // arUnicaucaB5Plugin
    public function execute($request)
    {
        parent::execute($request);

        // Solo se llega aquí sin redirigir si el POST no fue válido: el formulario vuelve con lo enviado.
        if ($request->isMethod('post')) {
            arUnicaucaCatalogingResubmit::restoreChoices($this->form);
        }
    }

    protected function earlyExecute()
    {
        // arUnicaucaB5Plugin: upstream toma el padre del alta del parámetro `parent` (el hidden que cambia la cascada) y,
        // si no resuelve a un recurso, llama a QubitAcl::check(null) → HTTP 500. Un valor que no es una descripción se
        // descarta antes: upstream usa entonces el nivel superior (y comprueba `create` sobre él), como sin `parent`.
        if ($this->isNewDescription() && $this->request->hasParameter('parent')) {
            $value = $this->request->getParameter('parent');
            if (!is_string($value) || !(arUnicaucaCatalogingResubmit::resource($value) instanceof QubitInformationObject)) {
                $this->request->getParameterHolder()->remove('parent');
            }
        }

        parent::earlyExecute();

        $this->isad = new sfIsadPlugin($this->resource);

        // arUnicaucaB5Plugin: cascada Fondo → Sección → Serie → Subserie para elegir dónde queda la descripción nueva.
        // Sin propiedad declarada a propósito: así `parentCascade` llega a la plantilla (variable de la action, como
        // levelProfiles). Null en edición, en duplicado o si no hay descripciones con esos niveles.
        $this->parentCascade = $this->isNewDescription() ? arUnicaucaCatalogingContext::parentCascade() : null;

        $title = $this->context->i18n->__('Add new archival description');
        if (isset($this->getRoute()->resource)) {
            if (1 > strlen($title = $this->resource->__toString())) {
                $title = $this->context->i18n->__('Untitled');
            }

            $title = $this->context->i18n->__('Edit %1%', ['%1%' => $title]);
        }

        $this->response->setTitle("{$title} - {$this->response->getTitle()}");

        $this->alternativeIdentifiersComponent = new InformationObjectAlternativeIdentifiersComponent($this->context, 'informationobject', 'alternativeIdentifiers');
        $this->alternativeIdentifiersComponent->resource = $this->resource;
        $this->alternativeIdentifiersComponent->execute($this->request);

        $this->eventComponent = new sfIsadPluginEventComponent($this->context, 'sfIsadPlugin', 'event');
        $this->eventComponent->resource = $this->resource;
        $this->eventComponent->execute($this->request);

        $this->publicationNotesComponent = new ObjectNotesComponent($this->context, 'object', 'notes');
        $this->publicationNotesComponent->resource = $this->resource;
        $this->publicationNotesComponent->execute($this->request, $options = ['type' => 'isadPublicationNotes']);

        $this->notesComponent = new ObjectNotesComponent($this->context, 'object', 'notes');
        $this->notesComponent->resource = $this->resource;
        $this->notesComponent->execute($this->request, $options = ['type' => 'isadNotes']);

        $this->archivistsNotesComponent = new ObjectNotesComponent($this->context, 'object', 'notes');
        $this->archivistsNotesComponent->resource = $this->resource;
        $this->archivistsNotesComponent->execute($this->request, $options = ['type' => 'isadArchivistsNotes']);
    }

    protected function addField($name)
    {
        switch ($name) {
            case 'creators':
                $criteria = new Criteria();
                $criteria->add(QubitEvent::OBJECT_ID, $this->resource->id);
                $criteria->add(QubitEvent::ACTOR_ID, null, Criteria::ISNOTNULL);
                $criteria->add(QubitEvent::TYPE_ID, QubitTerm::CREATION_ID);

                $value = $choices = [];
                foreach ($this->events = QubitEvent::get($criteria) as $item) {
                    $choices[$value[] = $this->context->routing->generate(null, [$item->actor, 'module' => 'actor'])] = $item->actor;
                }

                $this->form->setDefault('creators', $value);
                $this->form->setValidator('creators', new sfValidatorPass());
                $this->form->setWidget('creators', new sfWidgetFormSelect(['choices' => $choices, 'multiple' => true]));

                break;

            case 'appraisal':
                $this->form->setDefault('appraisal', $this->resource['appraisal']);
                $this->form->setValidator('appraisal', new sfValidatorString());
                $this->form->setWidget('appraisal', new sfWidgetFormTextarea());

                break;

            case 'languageNotes':
                $this->form->setDefault('languageNotes', $this->isad['languageNotes']);
                $this->form->setValidator('languageNotes', new sfValidatorString());
                $this->form->setWidget('languageNotes', new sfWidgetFormTextarea());

                break;

            // arUnicaucaB5Plugin
            case 'levelOfDescription':
                parent::addField($name);

                $widget = $this->form->getWidget('levelOfDescription');
                // Perfil por URL del término (solo agrupación/unidad), para la plantilla. Se calcula antes de agrupar las opciones.
                $this->levelProfiles = arUnicaucaCatalogingLevels::profileMap($widget->getOption('choices'));
                /* OCULTO-051
                   SERVÍA PARA: ofrecer en "Nivel de descripción" todos los niveles de AtoM, en dos grupos: "Niveles
                   principales" (Fondo, Sección, Serie, Subserie, Unidad documental compuesta y simple) y "Otros niveles"
                   (Colección, Parte, Record group, Subfondo...).
                   MOTIVO: el archivo solo maneja Fondo, Sección, Serie, Subserie, Unidad documental compuesta y Unidad
                   documental simple. Se conserva el nivel actual de una ficha que ya tenga otro, para no perderlo al guardar.
                   Código original:
                $widget->setOption('choices', arUnicaucaCatalogingLevels::group(
                    $widget->getOption('choices'),
                    $this->context->i18n->__('Niveles principales'),
                    $this->context->i18n->__('Otros niveles')
                ));
                */
                $widget->setOption('choices', arUnicaucaCatalogingLevels::visible(
                    $widget->getOption('choices'),
                    (string) $this->form->getDefault('levelOfDescription')
                ));

                break;

            case 'identifier':
                parent::addField($name);
                // KAN-164 (CD-09): AtoM deja `required` en falso y solo avisa después de guardar, así que se podía dejar la
                // signatura vacía al editar y se perdía (y el validador de signatura repetida ni se ejecutaba). `required` va
                // en el validador externo: con un valor vacío, `sfValidatorAnd` no llega a ejecutar los de dentro.
                $this->form->setValidator($name, new sfValidatorAnd([
                    new sfValidatorString(),
                    new sfValidatorCallback([
                        'callback' => [$this, 'validateUniqueUnitIdentifier'],
                    ], [
                        'invalid' => $this->context->i18n->__('Esta signatura ya está asignada a otra unidad documental.'),
                    ]),
                ], [
                    'required' => $this->mustFill('identifier'),
                    'trim' => true,
                ], [
                    'required' => arUnicaucaCatalogingLevels::PROFILE_UNIT === $this->submittedProfile()
                        ? $this->context->i18n->__('Escribe la signatura de la unidad documental.')
                        : $this->context->i18n->__('Escribe el identificador de la descripción.'),
                ]));

                break;

            case 'title':
                parent::addField($name);
                // KAN-164 (CD-02): una agrupación no puede quedar sin título ni signatura.
                $this->form->setValidator($name, new sfValidatorString(
                    ['required' => $this->mustFill('title')],
                    ['required' => $this->context->i18n->__('Escribe el título de la descripción (o su signatura).')]
                ));

                break;

            case 'extentAndMedium':
                parent::addField($name);
                // HAL-01 (CAT-02, CAT-04): AtoM solo avisaba de «Extensión y medio» después de guardar, y al editar se podía
                // vaciar Folios y perder el valor. En la unidad documental los Folios se exigen al crearla y no se pueden
                // vaciar si ya tenía un valor. Una ficha que llegó sin Folios del catálogo (7549, 3955) se sigue pudiendo
                // guardar así: no se obliga a inventar el dato.
                $this->form->setValidator($name, new sfValidatorString(
                    ['required' => $this->mustFill('extentAndMedium'), 'trim' => true],
                    ['required' => $this->context->i18n->__('Escribe los folios de la unidad documental.')]
                ));

                break;

            // arUnicaucaB5Plugin
            case 'remitentes':
            case 'destinatarios':
                $type = arUnicaucaCatalogingRoleEvents::getType(arUnicaucaCatalogingRoleEvents::ROLES[$name]);
                $events = arUnicaucaCatalogingRoleEvents::getEvents($this->resource, $type);
                $this->roleEvents[$name] = ['type' => $type, 'events' => $events];

                $value = $choices = [];
                foreach ($events as $item) {
                    $choices[$value[] = $this->context->routing->generate(null, [$item->actor, 'module' => 'actor'])] = $item->actor;
                }

                $this->form->setDefault($name, $value);
                $this->form->setValidator($name, new sfValidatorCallback(
                    ['callback' => [arUnicaucaCatalogingRoleEvents::class, 'cleanActors']],
                    ['invalid' => $this->context->i18n->__('Uno de los nombres no se pudo guardar. Quítalo y vuelve a agregarlo: elígelo de la lista o escríbelo completo.')]
                ));
                $this->form->setWidget($name, new sfWidgetFormSelect(['choices' => $choices, 'multiple' => true]));

                break;

            default:
                return parent::addField($name);
        }
    }

    /**
     * Perfil (unidad, agrupación o general) del nivel que llega al guardar. Fuera de un guardado no hay nada que exigir.
     */
    private function submittedProfile(): ?string
    {
        if (!$this->request->isMethod('post')) {
            return null;
        }

        // Elegir «sin nivel» al editar es explícito: no se hereda el nivel que la ficha tenía guardado (un Fondo editado
        // sin nivel y sin signatura se guardaba, y el mismo alta nueva se rechazaba).
        $posted = $this->request->getPostParameter('levelOfDescription');
        if (is_string($posted) && '' === trim($posted)) {
            return arUnicaucaCatalogingLevels::profile(null);
        }

        $level = $this->getSubmittedLevel();

        return arUnicaucaCatalogingLevels::profile($level instanceof QubitTerm ? $level : null);
    }

    /**
     * KAN-164: qué exige el servidor al guardar (el navegador no marca ningún campo como obligatorio).
     * - Signatura: obligatoria salvo en las agrupaciones (Fondo, Sección, Serie, Subserie), que pueden llevar solo el título.
     * - Título: una agrupación necesita al menos el título o la signatura. En la unidad documental el título es la signatura.
     */
    private function mustFill(string $field): bool
    {
        $profile = $this->submittedProfile();
        if (null === $profile) {
            return false;
        }

        if ('identifier' === $field) {
            return arUnicaucaCatalogingLevels::PROFILE_GROUPING !== $profile;
        }

        // HAL-01: Folios obligatorios al crear una unidad documental; al editarla, solo si ya tenía un valor.
        if ('extentAndMedium' === $field) {
            if (arUnicaucaCatalogingLevels::PROFILE_UNIT !== $profile) {
                return false;
            }
            if ($this->isNewDescription() || !isset($this->resource->id)) {
                return true;
            }

            return '' !== trim((string) $this->resource->getExtentAndMedium(['cultureFallback' => true]));
        }

        return arUnicaucaCatalogingLevels::PROFILE_GROUPING === $profile
            && '' === trim((string) $this->request->getPostParameter('identifier'));
    }

    /**
     * Prevent duplicate signatures among simple and compound documentary units.
     */
    public function validateUniqueUnitIdentifier(sfValidatorBase $validator, $value)
    {
        $identifier = trim((string) $value);
        if ('' === $identifier) {
            return $value;
        }

        $level = $this->getSubmittedLevel();

        if (!$level instanceof QubitTerm || arUnicaucaCatalogingLevels::PROFILE_UNIT !== arUnicaucaCatalogingLevels::profile($level)) {
            return $value;
        }

        $unitLevelIds = [];
        foreach (QubitTerm::getLevelsOfDescription() as $term) {
            if (arUnicaucaCatalogingLevels::PROFILE_UNIT === arUnicaucaCatalogingLevels::profile($term)) {
                $unitLevelIds[] = (int) $term->id;
            }
        }

        if ([] === $unitLevelIds) {
            return $value;
        }

        $placeholders = implode(',', array_fill(0, count($unitLevelIds), '?'));
        $parameters = array_merge([$identifier], $unitLevelIds, [(int) $this->resource->id]);
        $count = QubitPdo::fetchColumn(
            "SELECT COUNT(*) FROM information_object
             WHERE identifier = ? AND level_of_description_id IN ({$placeholders}) AND id <> ?",
            $parameters
        );

        if (0 < (int) $count) {
            throw new sfValidatorError($validator, 'invalid', ['value' => $value]);
        }

        return $value;
    }

    protected function getSubmittedLevel()
    {
        $value = $this->form->getValue('levelOfDescription');
        if (!is_string($value) || '' === $value) {
            $value = $this->request->getPostParameter('levelOfDescription');
        }

        if (is_string($value) && '' !== $value) {
            $params = $this->context->routing->parse(Qubit::pathInfo($value));
            if (isset($params['_sf_route']->resource)) {
                return $params['_sf_route']->resource;
            }
        }

        return $this->resource->levelOfDescription;
    }

    protected function processField($field)
    {
        switch ($field->getName()) {
            case 'title':
                $level = $this->getSubmittedLevel();
                if ($level instanceof QubitTerm
                    && arUnicaucaCatalogingLevels::PROFILE_UNIT === arUnicaucaCatalogingLevels::profile($level)
                ) {
                    $identifier = trim((string) $this->form->getValue('identifier'));
                    $this->resource['title'] = '' === $identifier ? null : $identifier;

                    break;
                }

                return parent::processField($field);

            case 'creators':
                $value = $filtered = [];
                foreach ($this->form->getValue('creators') as $item) {
                    $params = $this->context->routing->parse(Qubit::pathInfo($item));
                    $resource = $params['_sf_route']->resource;
                    $value[$resource->id] = $filtered[$resource->id] = $resource;
                }

                foreach ($this->events as $item) {
                    if (isset($value[$item->actor->id])) {
                        unset($filtered[$item->actor->id]);
                    } elseif (!isset($this->request->sourceId)) {
                        // Will be indexed when description is saved
                        $item->indexOnSave = false;

                        // Only delete event if it has no associated date and start/end date
                        if (null === $item->date && null === $item->startDate && null === $item->endDate) {
                            $item->delete();
                        } else {
                            // Handle specially as data wasn't created using ISAD template
                            $item->actor = null;
                            $item->save();
                        }
                    }
                }

                foreach ($filtered as $item) {
                    $event = new QubitEvent();
                    $event->actor = $item;
                    $event->typeId = QubitTerm::CREATION_ID;

                    $this->resource->eventsRelatedByobjectId[] = $event;
                }

                break;

            case 'languageNotes':
                $this->isad['languageNotes'] = $this->form->getValue('languageNotes');

                break;

            // arUnicaucaB5Plugin
            case 'remitentes':
            case 'destinatarios':
                $role = $this->roleEvents[$field->getName()];
                arUnicaucaCatalogingRoleEvents::sync(
                    $this->resource,
                    $role['type'],
                    $role['events'],
                    (array) $this->form->getValue($field->getName())
                );

                break;

            // arUnicaucaB5Plugin: en un alta, el `parent` lo puede cambiar la cascada "Pertenece a"; se valida antes de
            // usarlo. En edición y duplicado sigue el comportamiento nativo.
            case 'parent':
                if (!$this->isNewDescription()) {
                    return parent::processField($field);
                }
                $this->resource->parent = arUnicaucaCatalogingContext::chosenParent((string) $this->form->getValue('parent'), $this->parent);

                break;

            default:
                return parent::processField($field);
        }
    }

    // arUnicaucaB5Plugin: alta de una descripción nueva (ni edición ni duplicado).
    protected function isNewDescription(): bool
    {
        return !isset($this->getRoute()->resource) && !isset($this->request->source);
    }

    protected function processForm()
    {
        $this->resource->sourceStandard = 'ISAD(G) 2nd edition';

        $this->alternativeIdentifiersComponent->processForm();

        $this->eventComponent->processForm();

        $this->publicationNotesComponent->processForm();

        $this->notesComponent->processForm();

        $this->archivistsNotesComponent->processForm();

        $result = parent::processForm();

        // arUnicaucaB5Plugin: en un alta, el padre debe ser de un nivel superior al de la ficha (una Sección solo dentro
        // de un Fondo...). Ya procesados `parent` y `levelOfDescription`, si no se cumple se usa el ancestro válido más
        // cercano (arUnicaucaCatalogingContext::parentForLevel). El script de "Pertenece a" ya lo impide en pantalla.
        if ($this->isNewDescription() && $this->resource->parent instanceof QubitInformationObject) {
            $this->resource->parent = arUnicaucaCatalogingContext::parentForLevel($this->resource->parent, $this->resource->levelOfDescription);
        }

        return $result;
    }
}
