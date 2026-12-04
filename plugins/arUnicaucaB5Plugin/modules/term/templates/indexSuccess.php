<?php
/*
 * Ficha de un lugar (Navegar → Lugares → <lugar>): override de upstream/atom/apps/qubit/modules/term/templates/indexSuccess.php.
 *
 * Cambios respecto al original:
 *  - Encabezado con el mismo tratamiento que el listado de descripciones (kicker, título en azul profundo y trazo rojo).
 *    Sustituye al encabezado «N Descripción archivística resultados para <lugar>».
 *  - Las descripciones se muestran como fichas (.ah-results, scss/_search-results.scss) igual que en la búsqueda.
 *  - Una sola columna lateral (layout_2col): la columna derecha queda vacía al ocultar su contenido.
 *
 * Estilos propios: scss/_term.scss (todo bajo .ah-term y body.term.index:has(.ah-term)).
 */
?>
<?php if (QubitTaxonomy::PLACE_ID == $resource->taxonomyId) { ?>
<?php decorate_with('layout_2col'); ?>
<?php use_helper('Text'); ?>

<?php slot('sidebar'); ?>

  <?php echo get_partial('term/sidebar', [
      'resource' => $resource,
      'showTreeview' => $addBrowseElements,
      'search' => $search,
      'aggs' => $aggs,
      'listPager' => $listPager, ]); ?>

<?php end_slot(); ?>

<?php slot('title'); ?>

  <div class="multiline-header ah-results-header ah-term-header d-flex align-items-center gap-3 mb-3">
    <i class="fas fa-3x fa-map-marker-alt" aria-hidden="true"></i>
    <div>
      <p class="ah-action-page__kicker" id="heading-label"><?php echo render_title($resource->taxonomy); ?></p>
      <div class="ah-action-page__header">
        <h1 aria-describedby="heading-label"><?php echo render_title($resource); ?></h1>
      </div>
    </div>
  </div>

  <?php $ahIoCount = $addBrowseElements ? $pager->getNbResults() : 0; ?>
  <p class="ah-term-related">
    <i class="fas fa-file-alt" aria-hidden="true"></i>
    <?php echo __('Descripciones archivísticas relacionadas (%1%)', ['%1%' => $ahIoCount]); ?>
  </p>

  <?php /* OCULTO-065
     SERVÍA PARA: pestañas «Related Descripción archivística (N)» y «Related Registro de autoridad (N)» (componente
     term/navigateRelated). La segunda llevaba a los registros de autoridad relacionados con el lugar.
     MOTIVO: el archivo no maneja registros de autoridad en este prototipo (ver OCULTO-008).
     Código original:
  <?php echo get_component('term', 'navigateRelated', ['resource' => $resource]); ?>
  */ ?>

  <?php echo get_partial('term/errors', ['errorSchema' => $errorSchema]); ?>

  <?php if (QubitTerm::ROOT_ID != $resource->parentId) { ?>
    <?php echo include_partial('default/breadcrumb', ['resource' => $resource, 'objects' => $resource->getAncestors()->andSelf()->orderBy('lft')]); ?>
  <?php } ?>

  <?php echo get_component('default', 'translationLinks', ['resource' => $resource]); ?>

<?php end_slot(); ?>

<?php /* OCULTO-068 y OCULTO-069 (columna derecha de la ficha; se cambió layout_3col por layout_2col).
   OCULTO-068
   SERVÍA PARA: bloques «Importar SKOS» y «Exportar SKOS» (partial term/format).
   MOTIVO: el archivo no intercambia vocabularios SKOS; los lugares se crean al catalogar o por importación CSV.
   OCULTO-069
   SERVÍA PARA: datos «Resultados» (número de descripciones) y «No. término relacionado» (partial term/rightContextMenu).
   MOTIVO: el número de descripciones ya se muestra en la etiqueta del encabezado y los lugares no tienen términos subordinados.
   Código original:
<?php slot('context-menu'); ?>

  <nav>

    <?php echo get_partial('term/format', ['resource' => $resource]); ?>

    <?php if ($addBrowseElements) { ?>
      <?php echo get_partial('term/rightContextMenu', ['resource' => $resource, 'results' => $pager->getNbResults()]); ?>
    <?php } ?>

  </nav>

<?php end_slot(); ?>
*/ ?>

<?php slot('content'); ?>
<section class="ah-term" aria-labelledby="heading-label">

  <?php /* OCULTO-066
     SERVÍA PARA: bloque «Área de elementos» (encabezado plegable con enlace a editar y partial term/fields, que mostraba la
     taxonomía del término: «Taxonomía: Lugares»).
     MOTIVO: la taxonomía ya se indica en el encabezado de la ficha y la edición de lugares no se ofrece desde esta vista.
     Código original:
  <div id="content">
    <?php echo render_b5_section_heading(
        __('Elements area'),
        QubitAcl::check($resource, 'update'),
        [$resource, 'module' => 'term', 'action' => 'edit'],
        ['anchor' => 'elements-collapse', 'class' => 'rounded-top']
    ); ?>

    <?php echo get_partial('term/fields', ['resource' => $resource]); ?>
  </div>
  */ ?>

  <?php /* OCULTO-067
     SERVÍA PARA: barra de acciones (franja gris) con los botones «Editar», «Borrar» y «Agregar nuevo» del lugar
     (partial term/actions). Visible para usuarios con permiso de editar, borrar o crear términos.
     MOTIVO: los lugares se crean desde «Lugar de procedencia» al catalogar o por importación CSV; no se gestionan desde la
     ficha pública.
     Código original:
  <?php echo get_partial('term/actions', ['resource' => $resource]); ?>
  */ ?>

  <?php if ($addBrowseElements) { ?>

    <?php /* Sustituido (no es un oculto): el encabezado «N Descripción archivística resultados para <lugar>» se reemplaza por
       la etiqueta «Descripciones archivísticas relacionadas (N)» del encabezado de la página.
       Código original:
    <h1>
      <?php echo __('%1% %2% results for %3%', [
          '%1%' => $pager->getNbResults(),
          '%2%' => sfConfig::get('app_ui_label_informationobject'),
          '%3%' => render_title($resource), ]);
      ?>
    </h1>
    */ ?>

    <div class="ah-results-toolbar d-flex flex-wrap gap-2 mb-3">
      <?php if (isset($sf_request->onlyDirect)) { ?>
        <?php $params = $sf_data->getRaw('sf_request')->getGetParameters(); ?>
        <?php unset($params['onlyDirect']); ?>
        <?php unset($params['page']); ?>
        <a
          href="<?php echo url_for(
              [$resource, 'module' => 'term']
              + $params
          ); ?>"
          class="btn btn-sm atom-btn-white align-self-start mw-100 filter-tag d-flex">
          <span class="visually-hidden">
            <?php echo __('Remove filter:'); ?>
          </span>
          <span class="text-truncate d-inline-block">
            <?php echo __('Only results directly related'); ?>
          </span>
          <i aria-hidden="true" class="fas fa-times ms-2 align-self-center"></i>
        </a>
      <?php } ?>

      <div class="d-flex flex-wrap gap-2 ms-auto">
        <?php echo get_partial('default/sortPickers', ['options' => [
            'lastUpdated' => __('Date modified'),
            'alphabetic' => __('Title'),
            'referenceCode' => __('Reference code'),
            'date' => __('Start date'),
        ]]); ?>
      </div>
    </div>

    <?php if ($pager->getNbResults()) { ?>
      <div id="content" class="ah-results ah-term-results">
        <?php echo get_partial('term/directTerms', [
            'resource' => $resource,
            'aggs' => $aggs,
        ]); ?>

        <?php echo get_partial('search/searchResults', ['pager' => $pager, 'culture' => $culture]); ?>
      </div>
    <?php } else { ?>
      <div class="ah-term-empty">
        <i class="fas fa-file-alt" aria-hidden="true"></i>
        <p><?php echo __('Este lugar todavía no tiene descripciones archivísticas relacionadas.'); ?></p>
      </div>
    <?php } ?>
  <?php } ?>

</section>
<?php end_slot(); ?>

<?php if ($addBrowseElements) { ?>
  <?php slot('after-content'); ?>
    <?php echo get_partial('default/pager', ['pager' => $pager]); ?>
  <?php end_slot(); ?>
<?php } ?>

<?php } else { ?>
<?php // Materias, géneros, tipos de evento y demás términos: vista nativa de AtoM sin cambios. ?>
<?php include sfConfig::get('sf_app_module_dir').'/term/templates/indexSuccess.php'; ?>
<?php } ?>
