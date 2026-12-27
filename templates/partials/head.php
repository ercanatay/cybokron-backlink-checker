<?php
/**
 * Doctype, <html> and <head>. The page adds <body class="app">.
 *
 * @var string|null $title Page part of the title; the application name follows it
 */
$assets = dirname(__DIR__, 2) . '/public/assets/';
$asset = static fn (string $file): string => '/assets/' . $file . '?v=' . (int) @filemtime($assets . $file);
$pageTitle = isset($title) ? $title . ' - ' . $t('app.name') : $t('app.name');
?>
<!doctype html>
<html lang="<?= $e($locale) ?>" dir="<?= $isRtl ? 'rtl' : 'ltr' ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="light dark">
  <title><?= $e($pageTitle) ?></title>
  <link rel="stylesheet" href="<?= $e($asset('fonts.css')) ?>">
  <link rel="stylesheet" href="<?= $e($asset('bc.css')) ?>">
</head>
