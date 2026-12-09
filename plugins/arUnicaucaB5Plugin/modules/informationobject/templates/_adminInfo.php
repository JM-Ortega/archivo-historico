<?php /* Derivado de AtoM v2.10.2, apps/qubit/modules/informationobject/templates/_adminInfo.php. arUnicaucaB5Plugin (KAN-173): sin el estándar a mostrar (OCULTO-052). */ ?>
<div class="accordion-item">
  <h2 class="accordion-header" id="admin-heading">
    <button
      class="accordion-button collapsed"
      type="button"
      data-bs-toggle="collapse"
      data-bs-target="#admin-collapse"
      aria-expanded="false"
      aria-controls="admin-collapse">
      <?php echo __('Administration area'); ?>
    </button>
  </h2>
  <div id="admin-collapse" class="accordion-collapse collapse" aria-labelledby="admin-heading">
    <div class="accordion-body">
      <div class="row">

        <div class="col-md-6">
          <div class="mb-3">
            <h3 class="fs-6 mb-2">
              <?php echo __('Source language'); ?>
            </h3>
            <span class="text-muted">
              <?php if (isset($resource->sourceCulture)) { ?>
                <?php if ($sf_user->getCulture() == $resource->sourceCulture) { ?>
                  <?php echo format_language($resource->sourceCulture); ?>
                <?php } else { ?>
                  <div class="default-translation">
                    <?php echo link_to(
                        format_language($resource->sourceCulture),
                        ['sf_culture' => $resource->sourceCulture]
                            + $sf_data->getRaw('sf_request')->getParameterHolder()->getAll()
                    ); ?>
                  </div>
                <?php } ?>
              <?php } else { ?>
                <?php echo format_language($sf_user->getCulture()); ?>
              <?php } ?>
            </span>
          </div>

          <?php if (isset($resource->updatedAt)) { ?>
            <div class="mb-3">
              <h3 class="fs-6 mb-2">
                <?php echo __('Last updated'); ?>
              </h3>
              <span class="text-muted">
                <?php echo format_date($resource->updatedAt, 'f'); ?>
              </span>
            </div>
          <?php } ?>

          <?php if (0 < count($keymapEntries = $resource->fetchAllKeymapEntries())) { ?>
            <div class="mb-3">
              <h3 class="fs-6 mb-2">
                <?php echo __('Source name'); ?>
              </h3>
              <span class="text-muted">
                <?php foreach ($keymapEntries as $keymap) { ?>
                  <p><?php echo $keymap->sourceName; ?></p>
                <?php } ?>
              </span>
            </div>
          <?php } ?>
        </div>

        <?php /* OCULTO-052: «Estándar a mostrar» y «Hacerlo el predeterminado de los hijos». El archivo solo cataloga con ISAD(G); cambiar el estándar abría el formulario de otro estándar sin las validaciones. Restaurar: reponer el bloque original (col-md-6 con render_field de displayStandard y displayStandardUpdateDescendants) y quitar el caso del editAction. */ ?>

      </div>
    </div>
  </div>
</div>
