--TEST--
No spans are created when the instrumentation is disabled
--FILE--
<?php
putenv('OTEL_PHP_AUTOLOAD_ENABLED=true');
putenv('OTEL_TRACES_EXPORTER=console');
putenv('OTEL_METRICS_EXPORTER=none');
putenv('OTEL_LOGS_EXPORTER=none');
putenv('OTEL_PHP_DETECTORS=none');
putenv('OTEL_PHP_DISABLED_INSTRUMENTATIONS=wordpress');

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/Integration/Fixtures/wordpress.php';

wp_initial_constants();
echo 'done';
?>
--EXPECT--
done
