<?php
/**
 * Logo mark. Use it once per page: the gradient id must stay unique.
 *
 * @var string $surface Colour variable of the background behind the mark: "ink" (dark) or "surface" (card)
 */
?>
<svg viewBox="0 0 100 100" aria-hidden="true"><defs><linearGradient id="bcg1" x1="20" y1="16" x2="80" y2="84" gradientUnits="userSpaceOnUse"><stop offset="0" stop-color="#6366F1"></stop><stop offset="1" stop-color="#06B6D4"></stop></linearGradient></defs><circle cx="50" cy="50" r="30" fill="none" stroke="url(#bcg1)" stroke-width="11"></circle><circle cx="50" cy="50" r="8.5" fill="url(#bcg1)"></circle><circle cx="71.2" cy="28.8" r="7" fill="#06B6D4" style="stroke:var(--<?= $e($surface) ?>)" stroke-width="2.5"></circle></svg>
