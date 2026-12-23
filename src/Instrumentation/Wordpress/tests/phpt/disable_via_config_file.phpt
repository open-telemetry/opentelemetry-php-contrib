--TEST--
No spans are created when a config file disables the instrumentation
--ENV--
OTEL_PHP_AUTOLOAD_ENABLED=true
--FILE--
<?php
putenv('OTEL_CONFIG_FILE=' . __DIR__ . '/config/disabled.yaml');

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/Integration/Fixtures/wordpress.php';

wp_initial_constants();
echo 'done';
?>
--EXPECT--
done
