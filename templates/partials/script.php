<?php
/**
 * Script from public/assets. The Content Security Policy allows no scripts inside of the page.
 *
 * @var string $name File name without ".js"
 */
$file = $name . '.js';
?>
<script src="/assets/<?= $e($file) ?>?v=<?= (int) @filemtime(dirname(__DIR__, 2) . '/public/assets/' . $file) ?>" defer></script>
