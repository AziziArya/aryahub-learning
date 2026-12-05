<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= $e($v['title'] ?? 'AryaHub Learning') ?></title>
<link rel="stylesheet" href="<?= $e($v['base'] ?? '') ?>/assets/foundation.css">
</head>
<body>
<main><?= $content /* already-rendered inner template; the only unescaped output */ ?></main>
</body>
</html>
