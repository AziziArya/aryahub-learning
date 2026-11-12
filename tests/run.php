<?php
// Usage: TEST_DB_HOST=127.0.0.1 TEST_DB_NAME=x_test TEST_SCRATCH_DB=y_test TEST_DB_USER=.. TEST_DB_PASS=.. php tests/run.php [Filter]
// DESTRUCTIVE: drops every table in the two test databases. Both names must contain "test".
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$filter = $argv[1] ?? null;
$pass = 0; $fail = []; $skip = 0;
foreach (glob(__DIR__ . '/*Test.php') ?: [] as $file) {
    require_once $file;
    $class = basename($file, '.php');
    if ($filter !== null && stripos($class, $filter) === false) { continue; }
    foreach (get_class_methods($class) as $method) {
        if (!str_starts_with($method, 'test')) { continue; }
        $t = new $class();
        try {
            $t->setUp();
            $t->$method();
            $t->tearDown();
            $pass++;
            echo "  ok   $class::$method\n";
        } catch (TestSkipped $s) {
            $skip++;
            echo "  skip $class::$method ({$s->getMessage()})\n";
        } catch (Throwable $e) {
            $fail[] = "$class::$method";
            echo "  FAIL $class::$method\n       " . get_class($e) . ': ' . $e->getMessage() . "\n       at " . basename($e->getFile()) . ':' . $e->getLine() . "\n";
        }
    }
}
echo "\n" . ($pass + count($fail) + $skip) . " tests: $pass passed, " . count($fail) . " failed, $skip skipped (PHP " . PHP_VERSION . ")\n";
exit($fail === [] ? 0 : 1);
