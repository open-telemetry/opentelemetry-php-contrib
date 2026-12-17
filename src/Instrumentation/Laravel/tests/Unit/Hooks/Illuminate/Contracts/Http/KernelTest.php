<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Laravel\Unit\Hooks\Illuminate\Contracts\Http;

use Illuminate\Http\Request;
use OpenTelemetry\Contrib\Instrumentation\Laravel\Hooks\Illuminate\Contracts\Http\Kernel;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

class KernelTest extends TestCase
{
    public function test_http_method_is_null_for_an_invalid_override(): void
    {
        $request = Request::create('/', 'POST');
        $request->headers->set('X-HTTP-Method-Override', 'P@TCH');

        $this->assertNull($this->invokeGuard('httpMethod', $request));
    }

    public function test_http_method_is_the_request_method(): void
    {
        $this->assertSame('POST', $this->invokeGuard('httpMethod', Request::create('/', 'POST')));
    }

    private function invokeGuard(string $method, Request $request): ?string
    {
        $kernel = (new ReflectionClass(Kernel::class))->newInstanceWithoutConstructor();
        $reflectionMethod = new ReflectionMethod(Kernel::class, $method);

        /** @var ?string */
        return $reflectionMethod->invoke($kernel, $request);
    }
}
