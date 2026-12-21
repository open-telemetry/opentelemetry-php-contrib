--TEST--
No spans are created when the instrumentation is disabled
--ENV--
OTEL_PHP_AUTOLOAD_ENABLED=true
OTEL_TRACES_EXPORTER=console
OTEL_METRICS_EXPORTER=none
OTEL_LOGS_EXPORTER=none
OTEL_PHP_DETECTORS=none
OTEL_PHP_DISABLED_INSTRUMENTATIONS=wordpress
OTEL_PHP_TRACES_PROCESSOR=batch
--FILE--
<?php
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/Integration/Fixtures/wordpress.php';

wp_initial_constants();
echo 'done';
?>
--EXPECT--
done
