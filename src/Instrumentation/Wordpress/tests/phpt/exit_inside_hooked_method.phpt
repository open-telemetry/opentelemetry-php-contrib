--TEST--
Spans left open by an exit inside a hooked method end with the root span
--DESCRIPTION--
A REST API request exits from inside WP::parse_request(), under WP::main(). Post hooks
don't run on exit, so those spans are still open, with their scopes above the root's, when
the request ends.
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

wp_initial_constants();

$wp = new class() extends WP {
    public function parse_request(string|array $extra_query_vars = ''): bool
    {
        exit;
    }
};
$wp->main();
?>
--EXPECTF--
[
    {
        "name": "WP.init",
%A
        "name": "WP.parse_request",
%A
        "name": "WP.main",
%A
        "name": "GET \/index.php",
%A
]
