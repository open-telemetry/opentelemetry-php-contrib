--TEST--
The root span records a 5xx response as an error when the request ends
--DESCRIPTION--
The root span ends in a shutdown function. It is only exported if that runs
before the SDK's own shutdown flushes the span processor.
--FILE--
<?php
putenv('OTEL_PHP_AUTOLOAD_ENABLED=true');
putenv('OTEL_TRACES_EXPORTER=console');
putenv('OTEL_METRICS_EXPORTER=none');
putenv('OTEL_LOGS_EXPORTER=none');
putenv('OTEL_PHP_DETECTORS=none');

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME'] = '/index.php';

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/Integration/Fixtures/wordpress.php';

function is_admin(): bool
{
    return true;
}

wp_initial_constants();
http_response_code(500);
?>
--EXPECTF--
[
    {
        "name": "GET \/index.php",
%A
        "kind": "KIND_SERVER",
%A
            "wp.is_admin": true,
            "http.response.status_code": 500,
            "error.type": "500"
        },
        "status": {
            "code": "Error",
            "description": ""
        },
%A
]
