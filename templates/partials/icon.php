<?php
/**
 * Decorative 24x24 line icon.
 *
 * @var string $name Key of the map below
 */
$paths = [
    'alert' => 'M12 8v5M12 16.5v.01M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18z',
    'arrow-down' => 'M12 5v14M6 13l6 6 6-6',
    'arrow-up' => 'M12 19V5M6 11l6-6 6 6',
    'ban' => 'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zM6 6l12 12',
    'check' => 'M5 12.5l4.5 4.5L19 7.5',
    'chevron' => 'M9 6l6 6-6 6',
    'clock' => 'M12 7v5l3 2M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18z',
    'copy' => 'M9 9h10v11H9zM5 15V4h10',
    'cross' => 'M6 6l12 12M18 6L6 18',
    'external' => 'M14 5h5v5M19 5l-8 8M17 14v5H5V7h5',
    'lock' => 'M6 11h12v9H6zM8.5 11V8a3.5 3.5 0 0 1 7 0v3',
    'logout' => 'M10 5H5v14h5M15 8l4 4-4 4M19 12H10',
];
// Icons that point sideways are mirrored in right-to-left pages.
$flip = in_array($name, ['external', 'logout'], true) ? ' flip' : '';
?>
<svg class="i<?= $flip ?>" viewBox="0 0 24 24" aria-hidden="true"><path d="<?= $paths[$name] ?>"></path></svg>
