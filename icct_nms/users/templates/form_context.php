<?php
/** Shared POST context; Cacti's CSRF token is included in every mutation form. */
?>
<?php icct_nms_token(); ?>
<input type="hidden" name="id" value="<?= (int) $id ?>">
<input type="hidden" name="step" value="<?= icct_nms_h($step) ?>">
<input type="hidden" name="revision" value="<?= icct_nms_h($view['revision']) ?>">
