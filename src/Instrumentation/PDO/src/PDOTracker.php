<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\PDO;

use function explode;
use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\SemConv\Attributes\DbAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\SemConv\Incubating\Attributes\DbIncubatingAttributes;
use PDO;
use PDOStatement;
use function preg_match;
use function preg_split;
use function str_contains;
use function str_starts_with;
use function strtolower;
use function substr;
use function substr_count;
use Throwable;
use function trim;
use WeakMap;
use WeakReference;

/**
 * Remembers what is known about each connection, and which connection and `PDO::prepare` call
 * each statement came from.
 *
 * @phan-file-suppress PhanNonClassMethodCall,PhanTypeArraySuspicious
 */
final class PDOTracker
{
    /**
     * `db.system.name` for each PDO driver. A driver that is not here is reported as `other_sql`,
     * as are the drivers that connect to more than one database: `odbc`, and `dblib`, which
     * connects to both Microsoft SQL Server and Sybase.
     */
    private const SYSTEMS = [
        'mysql' => DbAttributes::DB_SYSTEM_NAME_VALUE_MYSQL,
        'pgsql' => DbAttributes::DB_SYSTEM_NAME_VALUE_POSTGRESQL,
        'sqlite' => DbIncubatingAttributes::DB_SYSTEM_NAME_VALUE_SQLITE,
        'sqlsrv' => DbAttributes::DB_SYSTEM_NAME_VALUE_MICROSOFT_SQL_SERVER,
        'oci' => DbIncubatingAttributes::DB_SYSTEM_NAME_VALUE_ORACLE_DB,
        'ibm' => DbIncubatingAttributes::DB_SYSTEM_NAME_VALUE_IBM_DB2,
        'informix' => DbIncubatingAttributes::DB_SYSTEM_NAME_VALUE_IBM_INFORMIX,
        'firebird' => DbIncubatingAttributes::DB_SYSTEM_NAME_VALUE_FIREBIRDSQL,
    ];

    /**
     * The conventions ask that `server.port` is left out when it is the default port of the database.
     */
    private const DEFAULT_PORTS = [
        DbAttributes::DB_SYSTEM_NAME_VALUE_MYSQL => 3306,
        DbAttributes::DB_SYSTEM_NAME_VALUE_MARIADB => 3306,
        DbAttributes::DB_SYSTEM_NAME_VALUE_POSTGRESQL => 5432,
        DbAttributes::DB_SYSTEM_NAME_VALUE_MICROSOFT_SQL_SERVER => 1433,
        DbIncubatingAttributes::DB_SYSTEM_NAME_VALUE_ORACLE_DB => 1521,
        DbIncubatingAttributes::DB_SYSTEM_NAME_VALUE_IBM_DB2 => 50000,
        DbIncubatingAttributes::DB_SYSTEM_NAME_VALUE_FIREBIRDSQL => 3050,
    ];

    /**
     * @var WeakMap<PDO, array<non-empty-string, int|string>>
     */
    private WeakMap $pdoToAttributesMap;
    /**
     * @var WeakMap<PDOStatement, WeakReference<PDO>>
     */
    private WeakMap $statementMapToPdoMap;
    /**
     * @var WeakMap<PDOStatement, WeakReference<SpanContextInterface>>
     */
    private WeakMap $preparedStatementToSpanMap;
    /**
     * @var WeakMap<PDOStatement, SqlQuery>
     */
    private WeakMap $statementToQueryMap;

    public function __construct()
    {
        /** @psalm-suppress PropertyTypeCoercion */
        $this->pdoToAttributesMap = new WeakMap();
        /** @psalm-suppress PropertyTypeCoercion */
        $this->statementMapToPdoMap = new WeakMap();
        /** @psalm-suppress PropertyTypeCoercion */
        $this->preparedStatementToSpanMap = new WeakMap();
        /** @psalm-suppress PropertyTypeCoercion */
        $this->statementToQueryMap = new WeakMap();
    }

    /**
     * Maps a statement to the PDO instance and the span context it was created in
     *
     * @param SqlQuery|null $query what the spans of the statement report about its query
     */
    public function trackStatement(PDOStatement $statement, PDO $pdo, SpanContextInterface $spanContext, ?SqlQuery $query = null): void
    {
        $this->statementMapToPdoMap[$statement] = WeakReference::create($pdo);
        $this->preparedStatementToSpanMap[$statement] = WeakReference::create($spanContext);
        if ($query !== null) {
            $this->statementToQueryMap[$statement] = $query;
        }
    }

    /**
     * Maps a statement back to the connection attributes.
     *
     * @return array<non-empty-string, int|string>
     */
    public function trackedAttributesForStatement(PDOStatement $statement): array
    {
        $pdo = ($this->statementMapToPdoMap[$statement] ?? null)?->get();
        if ($pdo === null) {
            return [];
        }

        return $this->trackedAttributesForPdo($pdo);
    }

    /**
     * What the spans of a statement report about its query. A statement that did not come through
     * a hook is not known to be a prepared one, so the literals in its query are not reported.
     */
    public function queryForStatement(PDOStatement $statement, ?string $system): SqlQuery
    {
        return $this->statementToQueryMap[$statement] ??= SqlQuery::literal($statement->queryString, $system);
    }

    /**
     * Records the attributes of a connection, from the DSN it was made with and from the connection itself.
     *
     * @return array<non-empty-string, int|string>
     */
    public function trackPdoAttributes(PDO $pdo, string $dsn): array
    {
        $attributes = self::attributesFromDsn($dsn);

        try {
            /** @var mixed $driver */
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $system = self::SYSTEMS[$driver] ?? DbIncubatingAttributes::DB_SYSTEM_NAME_VALUE_OTHER_SQL;
            if ($system === DbAttributes::DB_SYSTEM_NAME_VALUE_MYSQL && self::isMariaDb($pdo)) {
                $system = DbAttributes::DB_SYSTEM_NAME_VALUE_MARIADB;
            }
        } catch (Throwable) {
            // The driver does not say what it is, so what the DSN says stands.
            $system = $attributes[DbAttributes::DB_SYSTEM_NAME] ?? DbIncubatingAttributes::DB_SYSTEM_NAME_VALUE_OTHER_SQL;
        }
        $attributes[DbAttributes::DB_SYSTEM_NAME] = $system;

        // MariaDB is only told apart from MySQL once connected, and has the same default port.
        if (($attributes[ServerAttributes::SERVER_PORT] ?? null) === (self::DEFAULT_PORTS[$system] ?? null)) {
            unset($attributes[ServerAttributes::SERVER_PORT]);
        }

        return $this->pdoToAttributesMap[$pdo] = $attributes;
    }

    /**
     * The attributes of a connection. A connection that was made before the hooks were registered
     * is known by its driver alone.
     *
     * @return array<non-empty-string, int|string>
     */
    public function trackedAttributesForPdo(PDO $pdo): array
    {
        return $this->pdoToAttributesMap[$pdo] ?? $this->trackPdoAttributes($pdo, '');
    }

    public function getSpanForPreparedStatement(PDOStatement $statement): ?SpanContextInterface
    {
        return ($this->preparedStatementToSpanMap[$statement] ?? null)?->get();
    }

    /**
     * The server sends its version when the connection is made, so asking for it does not send a query.
     */
    private static function isMariaDb(PDO $pdo): bool
    {
        try {
            /** @var mixed $version */
            $version = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        } catch (Throwable) {
            return false;
        }

        return is_string($version) && stripos($version, 'mariadb') !== false;
    }

    /**
     * What a DSN says about the connection it makes: `db.system.name`, `db.namespace`,
     * `server.address` and `server.port`. The user and the password in a DSN are never read.
     *
     * `db.namespace` is the database the connection was made to. It is not updated when a
     * query changes the database, as that could only be found out with a query of its own.
     *
     * @return array<non-empty-string, int|string>
     */
    public static function attributesFromDsn(string $dsn): array
    {
        if (!str_contains($dsn, ':')) {
            // An alias for a DSN in php.ini, or no DSN at all.
            return [];
        }
        [$driver, $parameters] = array_pad(explode(':', $dsn, 2), 2, '');
        $driver = strtolower($driver);
        $system = self::SYSTEMS[$driver] ?? DbIncubatingAttributes::DB_SYSTEM_NAME_VALUE_OTHER_SQL;
        $attributes = [DbAttributes::DB_SYSTEM_NAME => $system];

        if ($driver === 'sqlite') {
            if ($parameters === ':memory:') {
                $attributes[DbAttributes::DB_NAMESPACE] = 'memory';
            } elseif ($parameters !== '') {
                $attributes[DbAttributes::DB_NAMESPACE] = $parameters;
            }

            return $attributes;
        }

        $address = $port = $instance = $database = null;

        // The pgsql driver also takes its parameters separated by spaces.
        foreach (preg_split($driver === 'pgsql' ? '/[;\s]+/' : '/;/', $parameters) ?: [] as $index => $parameter) {
            $parameter = trim($parameter);
            if ($parameter === '') {
                continue;
            }
            if (!str_contains($parameter, '=')) {
                // The host first, without a name: mysql:localhost:3306;dbname=test
                if ($index === 0 && $driver === 'mysql') {
                    $address = $parameter;
                }

                continue;
            }
            [$name, $value] = array_pad(explode('=', $parameter, 2), 2, '');
            $value = trim($value);
            if ($value === '') {
                continue;
            }
            switch (strtolower(trim($name))) {
                case 'host':
                case 'server':
                case 'unix_socket':
                    $address = $value;

                    break;
                case 'port':
                    $port = $value;

                    break;
                case 'dbname':
                case 'database':
                    $database = $value;

                    break;
            }
        }

        // An Oracle connect string in place of a database name: //host:1521/service
        if ($database !== null && $address === null && preg_match('~^//([^:/]+)(?::(\d+))?(?:/(.*))?$~', $database, $matches) === 1) {
            $address = $matches[1];
            $port = ($matches[2] ?? '') !== '' ? $matches[2] : $port;
            $database = ($matches[3] ?? '') !== '' ? $matches[3] : null;
        }

        if ($address !== null) {
            // Microsoft SQL Server: tcp:host\instance,port
            if (str_starts_with(strtolower($address), 'tcp:')) {
                $address = substr($address, 4);
            }
            if (preg_match('/^(.*),(\d+)$/', $address, $matches) === 1) {
                [, $address, $port] = $matches;
            }
            if (preg_match('/^([^\\\\]+)\\\\(.+)$/', $address, $matches) === 1) {
                [, $address, $instance] = $matches;
            }
            // host:port, but not an IPv6 address.
            if (substr_count($address, ':') === 1 && preg_match('/^(.*):(\d+)$/', $address, $matches) === 1) {
                [, $address, $port] = $matches;
            }
        }

        if ($address !== null && $address !== '') {
            $attributes[ServerAttributes::SERVER_ADDRESS] = $address;
        }
        if ($port !== null && preg_match('/^\d+$/', $port) === 1 && (int) $port !== (self::DEFAULT_PORTS[$system] ?? null)) {
            $attributes[ServerAttributes::SERVER_PORT] = (int) $port;
        }
        // Microsoft SQL Server asks for the name of an instance before that of the database.
        $namespace = implode('|', array_filter([$instance, $database], static fn (?string $part): bool => $part !== null));
        if ($namespace !== '') {
            $attributes[DbAttributes::DB_NAMESPACE] = $namespace;
        }

        return $attributes;
    }
}
