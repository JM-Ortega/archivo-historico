<?php decorate_with('layout_2col'); ?>

<?php slot('sidebar'); ?>
  <?php echo get_partial('search/searchOptions', ['active' => 'basic']); ?>
<?php end_slot(); ?>

<?php slot('title'); ?>
  <header class="ah-page-header ah-clipboard-load-header">
    <p class="ah-page-kicker"><?php echo __('Gestión archivística'); ?></p>
    <h1><?php echo __('Cargar portapapeles'); ?></h1>
    <p class="ah-page-subtitle"><?php echo __('Restore a previously saved clipboard'); ?></p>
  </header>
<?php end_slot(); ?>

<?php slot('content'); ?>
  <div class="ah-clipboard-load">
    <div class="ah-clipboard-load__notice">
      <i class="fas fa-info-circle" aria-hidden="true"></i>
      <div>
        <p><?php echo __('Use esta página para recuperar una selección de descripciones que guardó antes con el botón «Guardar» del portapapeles.'); ?></p>
        <p><?php echo __('Escriba el número (ID) que obtuvo al guardar y elija qué hacer con las descripciones que tiene ahora en el portapapeles:'); ?></p>
        <ul class="mb-0">
          <li><?php echo __('%1%Agregar a las actuales%2%: suma las descripciones guardadas a las que ya tiene.', ['%1%' => '<strong>', '%2%' => '</strong>']); ?></li>
          <li><?php echo __('%1%Reemplazar las actuales%2%: borra lo que tiene ahora y deja solo las descripciones guardadas.', ['%1%' => '<strong>', '%2%' => '</strong>']); ?></li>
        </ul>
      </div>
    </div>

    <?php echo $form->renderFormTag(url_for(['module' => 'clipboard', 'action' => 'load']), ['id' => 'clipboard-load-form']); ?>
      <?php echo $form->renderHiddenFields(); ?>

      <div class="ah-clipboard-load__panel">
        <h2 class="ah-clipboard-load__title"><?php echo __('Opciones de carga'); ?></h2>
        <div class="ah-clipboard-load__body">
          <?php echo render_field($form->clipboardPassword->label(__('Clipboard ID'))); ?>
          <?php $form->mode->getWidget()->setOption('choices', ['merge' => __('Agregar a las descripciones actuales'), 'replace' => __('Reemplazar las descripciones actuales')]); ?>
          <?php echo render_field($form->mode->label(__('¿Qué hacer con el portapapeles actual?'))); ?>
        </div>
      </div>

      <ul class="actions ah-clipboard-load__actions mb-0 nav gap-2">
        <li><input class="btn atom-btn-outline-light" type="submit" name="load" value="<?php echo __('Cargar'); ?>"/></li>
        <li><input class="btn atom-btn-outline-light" type="submit" name="loadView" value="<?php echo __('Cargar y ver'); ?>"/></li>
      </ul>
    </form>
  </div>
<?php end_slot(); ?>
