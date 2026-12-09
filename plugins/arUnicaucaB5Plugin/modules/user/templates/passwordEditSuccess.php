<?php decorate_with('layout_1col.php'); ?>

<?php slot('title'); ?>
  <div class="ah-user-admin">
    <a class="ah-user-back" href="<?php echo url_for([$resource, 'module' => 'user']); ?>">
      <i class="fas fa-chevron-left" aria-hidden="true"></i>
      <?php echo __('Volver al usuario'); ?>
    </a>
    <header class="ah-user-page-head">
      <p class="ah-user-eyebrow"><?php echo __('Administración del sistema'); ?></p>
      <h1><?php echo __('Cambiar contraseña'); ?></h1>
      <p class="ah-user-lead">
        <?php echo __('Actualice la contraseña de la cuenta %1%.', ['%1%' => render_title($resource)]); ?>
      </p>
    </header>
  </div>
<?php end_slot(); ?>

<?php slot('content'); ?>
<div class="ah-user-admin">

  <?php if ($form->hasErrors() || $form->hasGlobalErrors()) { ?>
    <div class="alert alert-danger" role="alert">
      <strong><?php echo __('No se pudo cambiar la contraseña.'); ?></strong>
      <?php echo __('Revise los campos marcados e inténtelo de nuevo.'); ?>
    </div>
  <?php } ?>

  <?php echo $form->renderGlobalErrors(); ?>
  <?php echo $form->renderFormTag(url_for([$resource, 'module' => 'user', 'action' => 'passwordEdit']), ['id' => 'editForm']); ?>
    <?php echo $form->renderHiddenFields(); ?>

    <section class="ah-user-panel" aria-labelledby="ah-user-password-title">
      <div class="ah-user-panel-head">
        <span class="ah-user-panel-icon"><i class="fas fa-key" aria-hidden="true"></i></span>
        <div>
          <h2 id="ah-user-password-title"><?php echo __('Seguridad de la cuenta'); ?></h2>
          <p><?php echo __('Elija una contraseña segura y confírmela para guardar el cambio.'); ?></p>
        </div>
      </div>

      <div class="ah-user-panel-body">
        <div
          hidden
          class="password-strength-settings"
          data-not-strong="<?php echo __('Your password is not strong enough.'); ?>"
          data-strength-title="<?php echo __('Password strength:'); ?>"
          data-require-strong-password="<?php echo sfConfig::get('app_require_strong_passwords', false); ?>"
          data-too-short="<?php echo __('Make it at least six characters'); ?>"
          data-add-lower-case="<?php echo __('Add lowercase letters'); ?>"
          data-add-upper-case="<?php echo __('Add uppercase letters'); ?>"
          data-add-numbers="<?php echo __('Add numbers'); ?>"
          data-add-punctuation="<?php echo __('Add punctuation'); ?>"
          data-username="<?php echo esc_entities($resource->username); ?>"
          data-same-as-username="<?php echo __('Make it different from your username'); ?>"
          data-confirm-failure="<?php echo __('Your password confirmation did not match your password.'); ?>"
        ></div>

        <?php if (sfConfig::get('app_require_strong_passwords')) { ?>
          <p class="ah-user-hint">
            <?php echo __('La contraseña debe tener al menos 8 caracteres y combinar al menos tres de estos tipos: mayúsculas, minúsculas, números y símbolos.'); ?>
          </p>
        <?php } ?>

        <div class="ah-user-grid">
          <?php echo render_field($form->password->label(__('Nueva contraseña')), null, ['class' => 'password-strength', 'required' => 'required', 'data-ah-password-toggle' => 'true']); ?>
          <?php echo render_field($form->confirmPassword->label(__('Confirmar contraseña')), null, ['class' => 'password-confirm', 'required' => 'required', 'data-ah-password-toggle' => 'true']); ?>
        </div>

        <div class="template ah-user-strength" hidden>
          <div class="ah-user-note">
            <label class="form-label"><?php echo __('Password strength:'); ?></label>
            <div class="progress mb-2">
              <div class="progress-bar w-0" role="progressbar" aria-valuenow="0" aria-valuemin="0" aria-valuemax="100"></div>
            </div>
          </div>
        </div>
      </div>
    </section>

    <ul class="actions ah-user-actions nav gap-2">
      <li><?php echo link_to(__('Cancelar'), [$resource, 'module' => 'user'], ['class' => 'btn atom-btn-outline-light', 'role' => 'button']); ?></li>
      <li><input class="btn atom-btn-outline-success" type="submit" value="<?php echo __('Guardar contraseña'); ?>"></li>
    </ul>

  </form>
</div>
<?php end_slot(); ?>
