--TEST--
A config file can opt in to the query text on wpdb query spans
--ENV--
OTEL_PHP_AUTOLOAD_ENABLED=true
--FILE--
<?php
putenv('OTEL_CONFIG_FILE=' . __DIR__ . '/config/query_text.yaml');

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/Integration/Fixtures/wordpress.php';

(new wpdb('user', 'secret', 'wordpress', 'localhost'))->query('SELECT 1');
?>
--EXPECTF--
%A
        "name": "wpdb.query",
%A
            "db.query.text": "SELECT 1"
%A
