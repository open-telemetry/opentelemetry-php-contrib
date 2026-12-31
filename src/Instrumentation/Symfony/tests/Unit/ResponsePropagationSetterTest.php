<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Instrumentation\Symfony\tests\Unit;

use OpenTelemetry\Contrib\Instrumentation\Symfony\ResponsePropagationSetter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

class ResponsePropagationSetterTest extends TestCase
{
    public function test_server_timing_is_added_to_the_application_metrics(): void
    {
        $response = new Response();
        $response->headers->set('Server-Timing', 'db;dur=53');

        ResponsePropagationSetter::instance()->set($response, 'server-timing', 'traceparent;desc="00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01"');

        $this->assertSame(
            ['db;dur=53', 'traceparent;desc="00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01"'],
            $response->headers->all('server-timing')
        );
    }

    public function test_server_timing_metric_with_the_same_name_is_replaced(): void
    {
        $response = new Response();
        $response->headers->set('Server-Timing', ['db;dur=53', 'traceparent;desc="00-0af7651916cd43dd8448eb211c80319c-00f067aa0ba902b7-01"']);

        ResponsePropagationSetter::instance()->set($response, 'server-timing', 'traceparent;desc="00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01"');

        $this->assertSame(
            ['db;dur=53', 'traceparent;desc="00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01"'],
            $response->headers->all('server-timing')
        );
    }

    public static function combinedLines(): array
    {
        return [
            'traceparent first' => ['traceparent;desc="00-0af7651916cd43dd8448eb211c80319c-00f067aa0ba902b7-01", db;dur=53'],
            'traceparent last' => ['db;dur=53, traceparent;desc="00-0af7651916cd43dd8448eb211c80319c-00f067aa0ba902b7-01"'],
        ];
    }

    /**
     * @dataProvider combinedLines
     */
    public function test_server_timing_metric_with_the_same_name_is_replaced_in_a_combined_line(string $line): void
    {
        $response = new Response();
        $response->headers->set('Server-Timing', $line);

        ResponsePropagationSetter::instance()->set($response, 'server-timing', 'traceparent;desc="00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01"');

        $this->assertSame(
            ['db;dur=53', 'traceparent;desc="00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01"'],
            $response->headers->all('server-timing')
        );
    }

    public function test_server_timing_comma_in_a_quoted_description_is_kept(): void
    {
        $response = new Response();
        $response->headers->set('Server-Timing', 'cache;desc="hit, warm";dur=2');

        ResponsePropagationSetter::instance()->set($response, 'server-timing', 'traceparent;desc="00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01"');

        $this->assertSame(
            ['cache;desc="hit, warm";dur=2', 'traceparent;desc="00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01"'],
            $response->headers->all('server-timing')
        );
    }

    public function test_server_timing_long_metric_keeps_the_others(): void
    {
        $line = sprintf('db;dur=12, app;desc="%s", cache;desc="hit"', str_repeat('x', 100000));
        $response = new Response();
        $response->headers->set('Server-Timing', $line);

        ResponsePropagationSetter::instance()->set($response, 'server-timing', 'traceparent;desc="00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01"');

        $this->assertSame(
            [$line, 'traceparent;desc="00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01"'],
            $response->headers->all('server-timing')
        );
    }

    public function test_server_timing_line_that_cannot_be_split_is_kept_as_is(): void
    {
        $response = new Response();
        $response->headers->set('Server-Timing', 'a;desc="x, y, b');

        ResponsePropagationSetter::instance()->set($response, 'server-timing', 'traceparent;desc="00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01"');

        $this->assertSame(
            ['a;desc="x, y, b', 'traceparent;desc="00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01"'],
            $response->headers->all('server-timing')
        );
    }

    public function test_other_headers_are_replaced(): void
    {
        $response = new Response();
        $response->headers->set('traceresponse', '00-0af7651916cd43dd8448eb211c80319c-00f067aa0ba902b7-01');

        ResponsePropagationSetter::instance()->set($response, 'traceresponse', '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01');

        $this->assertSame(['00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01'], $response->headers->all('traceresponse'));
    }
}
