<?php
// cPanel cron (hourly):  /usr/local/bin/php /home/USER/aryahub/bin/cron.php >/dev/null 2>&1
// Housekeeping: old rate-limit counters, expired sessions/reset tokens, timed-out quiz attempts.
declare(strict_types=1);
require __DIR__ . '/_boot.php';

use AryaHub\App;
use AryaHub\Core\Config;

$app = App::build(Config::load($root, $configFile));
$app['limiter']->purge();
$app['auth']->purgeExpired();
$swept = $app['attempts']->sweep();   // auto-submit timed-out quiz attempts, close attempts abandoned for 2+ days
$swept['focusEnded'] = $app['focus']->sweep();   // settle focus sessions nobody looked at
$swept['presenceRemoved'] = $app['presence']->purge();
$app['logger']->info('cron sweep', $swept);
$app['logger']->info('cron ran');
echo "ok\n";
