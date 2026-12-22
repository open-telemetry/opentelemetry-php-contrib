<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\PDO\Configuration;

use OpenTelemetry\API\Instrumentation\AutoInstrumentation\InstrumentationConfiguration;

final class PDOConfiguration implements InstrumentationConfiguration
{
    /**
     * @param bool $distributeStatementToLinkedSpans whether `PDOStatement::fetchAll` spans carry `db.query.text`
     *        as well as a link to the span of the `PDO::prepare` call, for backends that do not show links
     */
    public function __construct(
        public readonly bool $enabled = true,
        public readonly bool $distributeStatementToLinkedSpans = false,
    ) {
    }
}
