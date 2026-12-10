<?php
/** Shared outline icons; accessible names are supplied by the surrounding control. */
$paths = [
    'edit' => 'm16 3 5 5L8 21l-5 1 1-5ZM14 5l5 5',
    'delete' => 'M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7M14 10v7',
    'lock' => 'M5 10h14v11H5zM8 10V6a4 4 0 0 1 8 0v4M12 14v3',
    'copy' => 'M8 8h13v13H8zM16 8V3H3v13h5',
    'enable' => 'M5 12l4 4L19 6',
    'disable' => 'M5 12h14',
    'add' => 'M12 4v16M4 12h16',
    'remove' => 'M4 12h16',
    'grant' => 'M5 12l4 4L19 6',
    'revoke' => 'M5 5l14 14M19 5 5 19',
    'default' => 'M4 10a8 8 0 1 1 1 8M4 4v6h6',
]; ?>
<svg viewBox="0 0 24 24" aria-hidden="true"><path d="<?= $paths[$icon] ?>" /></svg>
