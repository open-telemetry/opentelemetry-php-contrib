<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Symfony;

use function assert;
use OpenTelemetry\Context\Propagation\PropagationSetterInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
final class ResponsePropagationSetter implements PropagationSetterInterface
{
    public static function instance(): self
    {
        static $instance;

        return $instance ??= new self();
    }

    /** @psalm-suppress InvalidReturnType
     *  @psalm-suppress PossiblyUnusedMethod
     */
    public function keys($carrier): array
    {
        assert($carrier instanceof Response);

        /** @psalm-suppress InvalidReturnStatement */
        return $carrier->headers->keys();
    }

    public function set(&$carrier, string $key, string $value): void
    {
        assert($carrier instanceof Response);

        if (strtolower($key) !== 'server-timing') {
            $carrier->headers->set($key, $value);

            return;
        }

        // Server-Timing can be sent more than once: keep the metrics already set, other than one with the same name.
        $name = self::metricName($value);
        $lines = [];
        foreach ($carrier->headers->all($key) as $line) {
            $metrics = self::metrics((string) $line);
            if (null === $metrics) {
                $lines[] = (string) $line;

                continue;
            }
            $kept = array_filter($metrics, static fn (string $metric): bool => self::metricName($metric) !== $name);
            if ([] !== $kept) {
                $lines[] = implode(', ', $kept);
            }
        }
        $lines[] = $value;
        $carrier->headers->set($key, $lines);
    }

    /**
     * Splits a header line into its comma-separated metrics, leaving commas in quoted strings alone.
     * Returns null for a line it can't split, such as one with an unclosed quote, which is then kept as is.
     *
     * @return list<string>|null
     */
    private static function metrics(string $line): ?array
    {
        $pattern = '/(?:[^,"]++|"(?:[^"\\\\]++|\\\\.)*+")++/';
        if (false === preg_match_all($pattern, $line, $matches) || '' !== trim((string) preg_replace($pattern, '', $line), " \t,")) {
            return null;
        }

        return array_values(array_filter(array_map('trim', $matches[0]), static fn (string $metric): bool => '' !== $metric));
    }

    private static function metricName(string $metric): string
    {
        return strtolower(trim(explode(';', $metric, 2)[0]));
    }
}
