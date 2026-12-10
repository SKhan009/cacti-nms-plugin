<?php
/** Keep each core section intact while separating value inputs from boolean switches. */
$inputFields = array_filter($fields, static fn($field) => ($field['method'] ?? '') !== 'checkbox');
$toggleFields = array_filter($fields, static fn($field) => ($field['method'] ?? '') === 'checkbox');
?>
<?php if ($inputFields): ?>
    <div class="group-field-grid group-settings-grid">
        <?php foreach ($inputFields as $name => $field): ?>
            <?php require __DIR__ . '/field.php'; ?>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php if ($toggleFields): ?>
    <div class="group-field-grid group-settings-grid group-settings-toggles <?= $inputFields
        ? 'has-inputs'
        : '' ?>">
        <?php foreach ($toggleFields as $name => $field): ?>
            <?php require __DIR__ . '/field.php'; ?>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
