<?php
// Creates the Persian sample content (titles start with "نمونه: "). Run it only when you want it; nothing calls it automatically.
//   php bin/seed-sample.php admin@example.com --yes
// The e-mail must belong to an active administrator, who becomes the author. Safe to run again: existing items are left alone.
declare(strict_types=1);
require __DIR__ . '/_boot.php';

use AryaHub\App;
use AryaHub\Core\Config;
use AryaHub\Http\Principal;
use AryaHub\Modules\Sample\SampleContent;

$email = strtolower(trim((string) ($argv[1] ?? '')));
if ($email === '' || ($argv[2] ?? '') !== '--yes') { fwrite(STDERR, "Usage: php bin/seed-sample.php <admin e-mail> --yes\n"); exit(1); }
$app = App::build(Config::load($root, $configFile));
$admin = $app['db']->one("SELECT id FROM users WHERE email = ? AND role = 'admin' AND account_status = 'active'", [$email]);
if ($admin === null) { fwrite(STDERR, "No active administrator with that e-mail.\n"); exit(1); }
$made = (new SampleContent($app['db'], $app['quizzes']))->run(new Principal((string) $admin['id'], 'admin', 'cli'));
$app['audit']->audit((string) $admin['id'], 'sample.seeded', 'user', (string) $admin['id'], $made);
foreach ($made as $kind => $n) { echo "$kind: $n created\n"; }
