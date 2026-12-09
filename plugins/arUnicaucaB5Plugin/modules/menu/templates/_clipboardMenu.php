<li class="nav-item dropdown d-flex flex-column">
  <a
    class="nav-link dropdown-toggle d-flex align-items-center p-0"
    href="#"
    id="<?php echo $menu->getName(); ?>-menu"
    role="button"
    data-bs-toggle="dropdown"
    aria-expanded="false"
    data-total-count-label="<?php echo __('records added'); ?>"
    data-alert-close="<?php echo __('Close'); ?>"
    data-load-alert-message="<?php echo __('No se pudo cargar el contenido del portapapeles. Recargue la página e intente de nuevo.'); ?>"
    data-export-alert-message="<?php echo __('El portapapeles está vacío. Agregue al menos una descripción antes de exportar.'); ?>"
    data-export-check-url="<?php echo url_for(['module' => 'clipboard', 'action' => 'exportCheck']); ?>"
    data-sync-url="<?php echo url_for(['module' => 'clipboard', 'action' => 'sync']); ?>"
    data-delete-alert-message="<?php echo __('Las descripciones que quitó se eliminarán del portapapeles al recargar la página. Si se equivocó, vuelva a marcarlas antes de recargar.'); ?>"
    <?php if ($sf_user->hasCredential(['editor', 'administrator'], false)) { ?>
      <?php $showAccessions = true; ?>
      data-show-accessions="1"
    <?php } else { ?>
      <?php $showAccessions = false; ?>
      data-show-accessions="0"
    <?php } ?>>
    <i class="fas fa-2x fa-fw fa-paperclip px-0 px-lg-2 py-2" data-bs-toggle="tooltip" data-bs-placement="bottom" data-bs-custom-class="d-none d-lg-block" title="<?php echo __('Clipboard'); ?>" aria-hidden="true"></i>
    <span class="d-lg-none mx-1" aria-hidden="true"><?php echo __('Clipboard'); ?></span>
    <span class="visually-hidden"><?php echo __('Clipboard'); ?></span>
  </a>
  <ul class="dropdown-menu dropdown-menu-end mb-2" aria-labelledby="<?php echo $menu->getName(); ?>-menu">
    <li><h6 class="dropdown-header"><?php echo __('Clipboard'); ?></h6></li>
    <li class="text-muted text-nowrap px-3 pb-2">
      <span id="counts-block" data-information-object-label="<?php echo __('Archival description count'); ?>" data-actor-object-label="<?php echo __('Authority record count'); ?>" data-repository-object-label="<?php echo __('Archival institution count'); ?>" <?php if ($showAccessions) { ?>data-accession-object-label="<?php echo __('Accession count'); ?>"<?php } ?>></span>
    </li>
    <?php foreach ($menu->getChildren() as $child) { ?>
      <?php if ($child->checkUserAccess()) { ?>
        <?php
        $clipboardLabels = [
            'clear' => 'Clear all selections',
            'clearAll' => 'Clear all selections',
            'clipboard' => 'Go to clipboard',
            'load' => 'Load clipboard',
            'save' => 'Save clipboard',
        ];
        $childName = $child->getName();
        $childLabel = $clipboardLabels[$childName] ?? $child->getLabel(['cultureFallback' => true]);
        ?>
        <li<?php echo isset($child->name) ? ' id="node_'.$child->name.'"' : ''; ?>><?php echo link_to(__($childLabel), $child->getPath(['getUrl' => true, 'resolveAlias' => true]), ['class' => 'dropdown-item']); ?></li>
      <?php } ?>
    <?php } ?>
  </ul>
</li>
