<?php
/**
 * Confirmation for a form that stays on the page. Its submit button opens the dialog with
 * data-confirm="<dialog id>"; without JavaScript that button submits the form directly.
 *
 * @var string $id
 * @var string $formId Form sent by the confirm button
 * @var string $heading
 * @var string $body
 * @var string $keepLabel
 * @var string $confirmLabel
 * @var bool|null $danger
 */
?>
<dialog class="dialog" id="<?= $e($id) ?>" aria-labelledby="<?= $e($id) ?>-title">
  <h2 id="<?= $e($id) ?>-title"><?= $e($heading) ?></h2>
  <p><?= $e($body) ?></p>
  <div class="actions">
    <button type="button" class="btn quiet" data-dialog-close><?= $e($keepLabel) ?></button>
    <button type="submit" form="<?= $e($formId) ?>" class="btn<?= !empty($danger) ? ' danger solid' : '' ?>"><span data-label><?= $e($confirmLabel) ?></span></button>
  </div>
</dialog>
