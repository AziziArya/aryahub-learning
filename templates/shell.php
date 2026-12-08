<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#16263A">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="AryaHub">
<meta name="robots" content="noindex">
<meta name="color-scheme" content="light dark">
<meta name="app-base" content="<?= $e($v['base'] ?? '') ?>">
<?php if ($v['inviteRequired'] ?? false): ?><meta name="invite-required" content="1">
<?php endif; ?><title><?= $e($v['title'] ?? 'AryaHub Learning') ?></title>
<script src="<?= $e($v['base'] ?? '') ?>/assets/js/theme-boot.js?v=<?= $e($v['version'] ?? '') ?>"></script>
<link rel="manifest" href="<?= $e($v['base'] ?? '') ?>/assets/manifest.webmanifest">
<link rel="apple-touch-icon" href="<?= $e($v['base'] ?? '') ?>/assets/icons/apple-touch-180.png">
<link rel="icon" type="image/png" href="<?= $e($v['base'] ?? '') ?>/assets/icons/icon-192.png">
<link rel="stylesheet" href="<?= $e($v['base'] ?? '') ?>/assets/css/fonts.css?v=<?= $e($v['version'] ?? '') ?>">
<link rel="stylesheet" href="<?= $e($v['base'] ?? '') ?>/assets/css/tokens.css?v=<?= $e($v['version'] ?? '') ?>">
<link rel="stylesheet" href="<?= $e($v['base'] ?? '') ?>/assets/css/base.css?v=<?= $e($v['version'] ?? '') ?>">
<link rel="stylesheet" href="<?= $e($v['base'] ?? '') ?>/assets/css/layout.css?v=<?= $e($v['version'] ?? '') ?>">
<link rel="stylesheet" href="<?= $e($v['base'] ?? '') ?>/assets/css/components.css?v=<?= $e($v['version'] ?? '') ?>">
<link rel="stylesheet" href="<?= $e($v['base'] ?? '') ?>/assets/css/study.css?v=<?= $e($v['version'] ?? '') ?>">
</head>
<body>
<div id="app"><noscript>برای استفاده از این برنامه باید JavaScript در مرورگر فعال باشد.</noscript></div>
<script type="module" src="<?= $e($v['base'] ?? '') ?>/assets/js/main.js?v=<?= $e($v['version'] ?? '') ?>"></script>
</body>
</html>
