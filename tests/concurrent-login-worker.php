<?php
// Helper of OneDeviceTest: one sign-in in its own process and database connection. Prints {"status":..,"jar":{..}}. Not a test.
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/ApiTestCase.php';

$cfg = Env::config(['rate_limit_enabled' => false, 'password' => ['algo' => 'argon2id', 'memory_kib' => 8, 'time_cost' => 1], 'mail' => ['driver' => 'log']]);
$app = AryaHub\App::build($cfg, new AryaHub\Database\Database(Env::dbConfig('TEST_DB_NAME')), new AryaHub\Core\Logger(sys_get_temp_dir() . '/aryahub-test-logs'));
$client = new Client($app['kernel']);
$status = $client->login($argv[1])->status;
echo json_encode(['status' => $status, 'jar' => $client->jar], JSON_THROW_ON_ERROR);
