--TEST--
An empty User-Agent header is left out of the root span
--DESCRIPTION--
Under php-fpm and Apache, the request headers come from getallheaders(), which keeps a header
sent with an empty value. The CLI has no getallheaders(), so the test defines one.
--ENV--
OTEL_PHP_AUTOLOAD_ENABLED=true
OTEL_TRACES_EXPORTER=none
OTEL_METRICS_EXPORTER=none
OTEL_LOGS_EXPORTER=none
OTEL_PHP_DETECTORS=none
--FILE--
<?php
use OpenTelemetry\API\Trace\Span;

function getallheaders(): array
{
    return ['Host' => 'example.com', 'User-Agent' => ''];
}

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/Integration/Fixtures/wordpress.php';

wp_initial_constants();

var_dump(Span::getCurrent()->toSpanData()->getAttributes()->has('user_agent.original'));
?>
--EXPECT--
bool(false)
