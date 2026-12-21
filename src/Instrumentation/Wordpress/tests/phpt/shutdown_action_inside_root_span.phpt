--TEST--
WordPress's shutdown action runs inside the root span
--DESCRIPTION--
wp-settings.php registers shutdown_action_hook() after wp_initial_constants(), where the root
span starts. Work done in the shutdown action belongs to the request, so the root span must
still be current then, and still be exported afterwards.
--ENV--
OTEL_PHP_AUTOLOAD_ENABLED=true
OTEL_TRACES_EXPORTER=console
OTEL_METRICS_EXPORTER=none
OTEL_LOGS_EXPORTER=none
OTEL_PHP_DETECTORS=none
OTEL_PHP_TRACES_PROCESSOR=batch
--FILE--
<?php
use OpenTelemetry\API\Trace\Span;

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME'] = '/index.php';

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/Integration/Fixtures/wordpress.php';

wp_initial_constants();

register_shutdown_function(static function (): void {
    var_dump(Span::getCurrent()->isRecording());
});
?>
--EXPECTF--
bool(true)
[
    {
        "name": "GET \/index.php",
%A
]
