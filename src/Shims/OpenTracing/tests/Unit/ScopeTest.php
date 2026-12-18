<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Shim\OpenTracing\Unit;

use OpenTelemetry\Contrib\Shim\OpenTracing\ScopeManager;
use OpenTracing as API;
use PHPUnit\Framework\TestCase;

class ScopeTest extends TestCase
{
    public function test_close_in_order_restores_the_previous_scope(): void
    {
        $scopeManager = new ScopeManager();
        $span = $this->createMock(API\Span::class);

        $scopeA = $scopeManager->activate($span, false);
        $scopeB = $scopeManager->activate($span, false);
        $scopeC = $scopeManager->activate($span, false);

        $scopeC->close();
        $this->assertSame($scopeB, $scopeManager->getActive());

        $scopeB->close();
        $this->assertSame($scopeA, $scopeManager->getActive());

        $scopeA->close();
        $this->assertNull($scopeManager->getActive());
    }

    public function test_close_skips_a_scope_closed_out_of_order(): void
    {
        $scopeManager = new ScopeManager();
        $span = $this->createMock(API\Span::class);

        $scopeA = $scopeManager->activate($span, false);
        $scopeB = $scopeManager->activate($span, false);
        $scopeC = $scopeManager->activate($span, false);

        // B is not the active scope, so closing it leaves C active.
        $scopeB->close();
        $this->assertSame($scopeC, $scopeManager->getActive());

        // Closing C passes over the closed B and restores A.
        $scopeC->close();
        $this->assertSame($scopeA, $scopeManager->getActive());

        $scopeA->close();
        $this->assertNull($scopeManager->getActive());
    }

    public function test_close_leaves_no_active_scope_when_all_earlier_scopes_are_closed(): void
    {
        $scopeManager = new ScopeManager();
        $span = $this->createMock(API\Span::class);

        $scopeA = $scopeManager->activate($span, false);
        $scopeB = $scopeManager->activate($span, false);

        // A is closed out of order, so B has no open scope to restore.
        $scopeA->close();
        $this->assertSame($scopeB, $scopeManager->getActive());

        $scopeB->close();
        $this->assertNull($scopeManager->getActive());
    }

    public function test_double_close_is_noop(): void
    {
        $scopeManager = new ScopeManager();
        $span = $this->createMock(API\Span::class);

        $scope = $scopeManager->activate($span, false);
        $scope->close();
        $scope->close();
        $this->assertNull($scopeManager->getActive());
    }
}
