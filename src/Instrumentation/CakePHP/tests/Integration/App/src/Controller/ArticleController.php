<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Instrumentation\CakePHP\Integration\App\src\Controller;

use Cake\Controller\Controller;
use Cake\Datasource\Exception\RecordNotFoundException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Exception\ServiceUnavailableException;
use Cake\View\JsonView;
use Psr\Http\Message\ResponseInterface;

/**
 * @psalm-suppress RedundantPropertyInitializationCheck
 */
class ArticleController extends Controller
{
    public function viewClasses(): array
    {
        return [JsonView::class];
    }

    public function index(): ResponseInterface
    {
        return $this->response;
    }
    public function update(): ResponseInterface
    {
        return $this->response;
    }

    /**
     * @throws \Exception
     */
    public function exception(): void
    {
        throw new \RuntimeException('kaboom');
    }

    public function missing(): void
    {
        throw new NotFoundException('No such article');
    }

    public function record(): void
    {
        throw new RecordNotFoundException('No such row');
    }

    public function unavailable(): void
    {
        throw new ServiceUnavailableException('Back soon');
    }

    public function view(): ResponseInterface
    {
        return $this->response;
    }

    public function clientErrorResponse(): ResponseInterface
    {
        return $this->response->withStatus(400);
    }

    public function serverErrorResponse(): ResponseInterface
    {
        return $this->response->withStatus(500);
    }

    public function add(): ResponseInterface
    {
        return $this->response;
    }

    public function body(): ResponseInterface
    {
        return $this->response->withStringBody('test123');
    }
}
