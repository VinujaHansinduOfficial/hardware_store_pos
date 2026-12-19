<?php
if (!isset($pageTitle)) { $pageTitle = APP_NAME; }
$csrfToken = \App\Core\Auth::csrfToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#d96b06">
    <meta name="csrf-token" content="<?= e($csrfToken) ?>">
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.webmanifest">
    <title><?= e($pageTitle) ?></title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/style.css?v=3">
</head>
<body>
<a class="skip-link" href="#main-content">Skip to main content</a>
