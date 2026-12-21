--TEST--
The root span leaves the status unset for a 4xx response
--ENV--
OTEL_PHP_AUTOLOAD_ENABLED=true
OTEL_TRACES_EXPORTER=console
OTEL_METRICS_EXPORTER=none
OTEL_LOGS_EXPORTER=none
OTEL_PHP_DETECTORS=none
OTEL_PHP_TRACES_PROCESSOR=batch
--FILE--
<?php
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME'] = '/index.php';

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/Integration/Fixtures/wordpress.php';

function is_admin(): bool
{
    return false;
}

wp_initial_constants();
http_response_code(404);
?>
--EXPECTF--
[
    {
        "name": "GET \/index.php",
%A
        "kind": "KIND_SERVER",
%A
            "wp.is_admin": false,
            "http.response.status_code": 404
        },
        "status": {
            "code": "Unset",
            "description": ""
        },
%A
]
