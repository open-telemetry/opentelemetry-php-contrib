--TEST--
The root span follows the HTTP options of a config file
--DESCRIPTION--
The config file replaces the sensitive query parameters, so `token` is redacted and `sig` is
not, and it opts in to the request body size.
--ENV--
OTEL_PHP_AUTOLOAD_ENABLED=true
--FILE--
<?php
putenv('OTEL_CONFIG_FILE=' . __DIR__ . '/config/http.yaml');

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['QUERY_STRING'] = 'p=1&token=abc&sig=xyz';
$_SERVER['CONTENT_LENGTH'] = '42';

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/Integration/Fixtures/wordpress.php';

wp_initial_constants();
?>
--EXPECTF--
[
    {
        "name": "POST \/index.php",
%A
            "url.query": "p=1&token=REDACTED&sig=xyz",
%A
            "http.request.body.size": 42
        },
%A
]
