<?php
  $ahOpen = $showAdvanced;
  foreach (['advSubmit', 'sort', 'sortDir', 'view', 'page'] as $ahParam) {
      if ($sf_request->hasParameter($ahParam)) {
          $ahOpen = false;
      }
  }
?>

<div class="accordion mb-3 adv-search" role="search">
  <div class="accordion-item">
    <h2 class="accordion-header" id="heading-adv-search">
      <button class="accordion-button<?php echo $ahOpen ? '' : ' collapsed'; ?>" type="button" data-bs-toggle="collapse" data-bs-target="#collapse-adv-search" aria-expanded="<?php echo $ahOpen ? 'true' : 'false'; ?>" aria-controls="collapse-adv-search" data-cy="advanced-search-toggle">
        <?php echo __('Advanced search options'); ?>
      </button>
    </h2>
    <div id="collapse-adv-search" class="accordion-collapse collapse<?php echo $ahOpen ? ' show' : ''; ?>" aria-labelledby="heading-adv-search">
      <div class="accordion-body">
        <?php echo $form->renderFormTag(url_for(['module' => 'informationobject', 'action' => 'browse']), ['name' => 'advanced-search-form', 'method' => 'get']); ?>

          <?php foreach ($hiddenFields as $name => $value) { ?>
            <input type="hidden" name="<?php echo $name; ?>" value="<?php echo $value; ?>"/>
          <?php } ?>
          <input type="hidden" name="advSubmit" value="1"/>
          <input type="hidden" name="showAdvanced" value="1"/>

              <div class="criteria mb-4">

            <?php if (isset($criteria)) { ?>

              <?php foreach ($criteria as $key => $item) { ?>

                <div class="criterion row align-items-center">

                  <div class="col-xl-auto mb-3 adv-search-boolean">
                    <select class="form-select" name="so<?php echo $key; ?>">
                      <option value="and"<?php echo 'and' == $item['operator'] ? ' selected="selected"' : ''; ?>><?php echo __('and'); ?></option>
                      <option value="or"<?php echo 'or' == $item['operator'] ? ' selected="selected"' : ''; ?>><?php echo __('or'); ?></option>
                      <option value="not"<?php echo 'not' == $item['operator'] ? ' selected="selected"' : ''; ?>><?php echo __('not'); ?></option>
                    </select>
                  </div>

                  <div class="col-xl-auto flex-grow-1 mb-3">
                    <input class="form-control" type="text" aria-label="<?php echo __('Search'); ?>" placeholder="<?php echo __('Search'); ?>" name="sq<?php echo $key; ?>" value="<?php echo $item['query']; ?>">
                  </div>

                  <div class="col-xl-auto mb-3 text-center">
                    <span class="form-text"><?php echo __('in'); ?></span>
                  </div>

                  <div class="col-xl-auto mb-3">

                    <select class="form-select" name="sf<?php echo $key; ?>">
                      <?php foreach ($fieldTypes as $val => $label) { ?>
                        <option value="<?php echo $val; ?>"<?php
                          echo ($item['field'] === $val) ? ' selected' : '';
                        ?>>
                          <?php echo $label; ?>
                        </option>
                      <?php } ?>
                    </select>
                  </div>

                  <div class="col-xl-auto mb-3">
                    <a href="#" class="delete-criterion" aria-label="<?php echo __('Eliminar criterio'); ?>">
                      <i aria-hidden="true" class="fas fa-times text-muted"></i>
                    </a>
                  </div>

                </div>

              <?php } ?>

            <?php } ?>

            <?php $count = isset($key) ? $key++ : 0; ?>

            <div class="criterion row align-items-center">

              <div class="col-xl-auto mb-3 adv-search-boolean">
                <select class="form-select" name="so<?php echo $count; ?>">
                  <option value="and"><?php echo __('and'); ?></option>
                  <option value="or"><?php echo __('or'); ?></option>
                  <option value="not"><?php echo __('not'); ?></option>
                </select>
              </div>

              <div class="col-xl-auto flex-grow-1 mb-3">
                <input class="form-control" type="text" aria-label="<?php echo __('Search'); ?>" placeholder="<?php echo __('Search'); ?>" name="sq<?php echo $count; ?>">
              </div>

              <div class="col-xl-auto mb-3 text-center">
                <span class="form-text"><?php echo __('in'); ?></span>
              </div>

              <div class="col-xl-auto mb-3">
                <select class="form-select" name="sf<?php echo $count; ?>">
                  <?php foreach ($fieldTypes as $val => $label) { ?>
                    <option value="<?php echo $val; ?>"<?php
                      echo ($item['field'] === $val) ? ' selected' : '';
                    ?>>
                      <?php echo $label; ?>
                    </option>
                  <?php } ?>
                </select>
              </div>

              <div class="col-xl-auto mb-3">
                <a href="#" class="d-none d-xl-block delete-criterion" aria-label="<?php echo __('Eliminar criterio'); ?>">
                  <i aria-hidden="true" class="fas fa-times text-muted"></i>
                </a>
                <a href="#" class="d-xl-none delete-criterion btn btn-outline-danger w-100 mb-3">
                  <?php echo __('Eliminar criterio'); ?>
                </a>
              </div>

            </div>

            <div class="add-new-criteria mb-3">
              <a id="add-criterion-dropdown-menu" class="btn atom-btn-white dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false"><?php echo __('Add new criteria'); ?></a>
              <ul class="dropdown-menu mt-2" aria-labelledby="add-criterion-dropdown-menu">
                <li><a class="dropdown-item" href="#" id="add-criterion-and"><?php echo __('And'); ?></a></li>
                <li><a class="dropdown-item" href="#" id="add-criterion-or"><?php echo __('Or'); ?></a></li>
                <li><a class="dropdown-item" href="#" id="add-criterion-not"><?php echo __('Not'); ?></a></li>
              </ul>
            </div>

          </div>

          <h5><?php echo __('Filter results by:'); ?></h5>

          <div class="criteria mb-4">

            <?php
              // El filtro "Nivel de descripción" solo muestra los
              // niveles que usan en el archivo, en ste orden.
              // Las opciones las arma el core (browseAction::addField
              // 'levels') con todos los términos de la taxonomía; aquí solo se
              // filtran para mostrarlas, sin borrar ni modificar términos.
              // Se compara con el nombre en español para que no dependa del
              // idioma de la interfaz ni de los ids de cada instalación.
              $ucAllowedLevels = [
                  'Fondo',
                  // 'Subfondo',          // OCULTO-060
                  'Sección',
                  'Serie',
                  'Subserie',
                  'Unidad documental compuesta',
                  'Unidad documental simple',
                  // 'Colección',         // OCULTO-061
                  // 'Parte',             // OCULTO-062
                  // 'Record group',      // OCULTO-063
              ];

              $ucLevelsWidget = sfOutputEscaper::unescape($form)->getWidget('levels');
              $ucLevelIds = [];
              foreach (array_keys($ucLevelsWidget->getOption('choices')) as $ucId) {
                  if ('' === (string) $ucId || null === $ucTerm = QubitTerm::getById($ucId)) {
                      continue;
                  }
                  $ucLevelIds[$ucTerm->getName(['culture' => 'es'])] = $ucId;
              }

              $ucLevelChoices = ['' => ''];
              foreach ($ucAllowedLevels as $ucName) {
                  if (isset($ucLevelIds[$ucName])) {
                      $ucLevelChoices[$ucLevelIds[$ucName]] = QubitTerm::getById($ucLevelIds[$ucName])->__toString();
                  }
              }
              $ucLevelsWidget->setOption('choices', $ucLevelChoices);
            ?>

            <div class="row">
              <div class="col-md-4">
                <?php echo render_field($form->levels->label(__('Level of description'))); ?>
              </div>

            </div>

          </div>

          <div class="accordion mb-4" id="other-search-options">
            <div class="accordion-item">
              <h6 class="accordion-header" id="heading-other-search-options">
                <button
                  class="accordion-button collapsed"
                  type="button"
                  data-bs-toggle="collapse"
                  data-bs-target="#collapse-other-search-options"
                  aria-expanded="false"
                  aria-controls="collapse-other-search-options">
                  <?php echo __('Otras opciones de busqueda'); ?>
                </button>
              </h6>
              <div
                id="collapse-other-search-options"
                class="accordion-collapse collapse"
                aria-labelledby="heading-other-search-options">
                <div class="accordion-body">

                  <div class="criteria mb-4">
                    <div class="row">

                      <div class="col-md-4">
                        <?php echo render_field($form->onlyMedia->label(__('%1% available', ['%1%' => sfConfig::get('app_ui_label_digitalobject')]))); ?>
                      </div>

                      <?php if ($findingAidsEnabled) { ?>
                        <div class="col-md-4">
                          <?php echo render_field($form->findingAidStatus->label(__('Finding aid'))); ?>
                        </div>
                      <?php } ?>

                    </div>

                    <div class="row">

                      <?php if ($showCopyright) { ?>
                        <div class="col-md-6">
                          <?php echo render_field($form->copyrightStatus->label(__('Copyright status'))); ?>
                        </div>
                      <?php } ?>

                      <?php if ($showMaterial) { ?>
                        <div class="col-md-6">
                          <?php echo render_field($form->materialType->label(__('General material designation'))); ?>
                        </div>
                      <?php } ?>

                      <fieldset class="col-12">
                        <legend class="visually-hidden"><?php echo __('Filtro de descripciones de nivel superior'); ?></legend>
                        <div class="d-grid d-sm-block">
                          <div class="form-check d-inline-block me-2">
                            <input class="form-check-input" type="radio" name="topLod" id="adv-search-top-lod-1" value="1" <?php echo $topLod ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="adv-search-top-lod-1"><?php echo __('Top-level descriptions'); ?></label>
                          </div>
                          <div class="form-check d-inline-block">
                            <input class="form-check-input" type="radio" name="topLod" id="adv-search-top-lod-0" value="0" <?php echo !$topLod ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="adv-search-top-lod-0"><?php echo __('All descriptions'); ?></label>
                          </div>
                        </div>
                      </fieldset>

                    </div>

                  </div>

                </div>
              </div>
            </div>
          </div>

          <div class="date-range-section">
          <h5><?php echo __('Filter by date range:'); ?></h5>

          <div class="criteria row mb-4">

            <div class="col-md-4 start-date">
              <?php echo render_field($form->startDate->label(__('Start')), null, ['type' => 'date', 'placeholder' => 'AAAA-MM-DD']); ?>
            </div>

            <div class="col-md-4 end-date">
              <?php echo render_field($form->endDate->label(__('End')), null, ['type' => 'date', 'placeholder' => 'AAAA-MM-DD']); ?>
            </div>

            <fieldset class="col-md-4 date-type">
              <legend class="fs-6">
                <span><?php echo __('Results'); ?></span>
                <button
                  type="button"
                  class="btn btn-link mb-1"
                  data-bs-toggle="tooltip"
                  data-bs-placement="auto"
                  title='<?php echo __(
                      'Use estas opciones para indicar cómo el rango de fechas filtra los resultados. «Exacto» significa que las fechas de inicio y fin de las descripciones devueltas deben estar completamente dentro del rango indicado. «Superposición» significa que se devolverá cualquier descripción cuya fecha de inicio o de fin toque o se superponga con el rango indicado.'
                  ); ?>'>
                  <i aria-hidden="true" class="fas fa-question-circle text-muted"></i>
                </button>
              </legend>
              <div class="d-grid d-sm-block">
                <div class="form-check d-inline-block me-2">
                  <input class="form-check-input" type="radio" name="rangeType" id="adv-search-date-range-inclusive" value="inclusive" <?php echo 'inclusive' == $rangeType ? 'checked' : ''; ?>>
                  <label class="form-check-label" for="adv-search-date-range-inclusive"><?php echo __('Overlapping'); ?></label>
                </div>
                <div class="form-check d-inline-block">
                  <input class="form-check-input" type="radio" name="rangeType" id="adv-search-date-range-exact" value="exact" <?php echo 'exact' == $rangeType ? 'checked' : ''; ?>>
                  <label class="form-check-label" for="adv-search-date-range-exact"><?php echo __('Exact'); ?></label>
                </div>
              </div>
            </fieldset>

          </div>

          <ul class="actions mb-1 nav gap-2 justify-content-center">
            <li><input type="button" class="btn atom-btn-outline-light reset" value="<?php echo __('Reset'); ?>"></li>
            <li><input type="submit" class="btn atom-btn-outline-light" value="<?php echo __('Search'); ?>"></li>
          </ul>
          </div>

        </form>
      </div>
    </div>
  </div>
</div>
