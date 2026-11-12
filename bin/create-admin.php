<?php
// Alternative to the /setup page (developer machines, or hosts with a terminal):
//   ADMIN_PASSWORD='a long passphrase' php bin/create-admin.php admin@example.com "Display Name"
// The password comes from the environment, not argv, so it does not appear in process lists or shell history.
declare(strict_types=1);
require __DIR__ . '/_boot.php';

use AryaHub\App;
use AryaHub\Core\Config;

[, $email, $name] = $argv + [null, null, 'Administrator'];
$password = getenv('ADMIN_PASSWORD');
if (!$email || !$password) { fwrite(STDERR, "Usage: ADMIN_PASSWORD=... php bin/create-admin.php <email> [display name]\n"); exit(1); }
$app = App::build(Config::load($root, $configFile));
$r = $app['auth']->provisionUser($email, $password, $name, 'admin');
echo $r['created'] ? "Created administrator $email.\n" : "$email already existed; role set to admin (password unchanged).\n";
