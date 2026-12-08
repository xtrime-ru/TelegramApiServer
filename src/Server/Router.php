<?php

namespace TelegramApiServer\Server;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\TimeoutCancellation;
use Amp\Http\HttpStatus;
use Amp\Http\Server\ErrorHandler;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use TelegramApiServer\Controllers\ApiController;
use TelegramApiServer\Controllers\EventsController;
use TelegramApiServer\Controllers\LogController;
use TelegramApiServer\Controllers\SystemController;
use TelegramApiServer\Logger;
use TelegramApiServer\MadelineProtoExtensions\ApiExtensions;
use TelegramApiServer\MadelineProtoExtensions\SystemApiExtensions;

use function Amp\async;
use function Amp\Http\Server\Middleware\stackMiddleware;

final class Router
{
    private \Amp\Http\Server\Router $router;
    private SocketHttpServer $server;

    public function __construct(SocketHttpServer $server, ErrorHandler $errorHandler)
    {
        $this->server = $server;
        $server->onStop(ApiController::stopQueue(...));
        $this->router = new \Amp\Http\Server\Router(
            httpServer: $server,
            logger: Logger::getInstance(),
            errorHandler: $errorHandler,
        );
        $this->setRoutes();
        $this->setFallback();
    }

    public function getRouter(): \Amp\Http\Server\Router
    {
        return $this->router;
    }

    private function setFallback(): void
    {
        $this->router->setFallback(new ClosureRequestHandler(static function (Request $request) {
            return ErrorResponses::get(HttpStatus::NOT_FOUND, 'Path not found');
        }));
    }

    private function setRoutes(): void
    {
        $middlewares = [
            new AccessLoggerMiddleware(Logger::getInstance()),
            new Authorization()
        ];
        $apiHandler = stackMiddleware(self::withResponseTimeout(ApiController::getRouterCallback()), ...$middlewares);
        $systemApiHandler = stackMiddleware(SystemController::getRouterCallback(), ...$middlewares);
        $eventsHandler = stackMiddleware(EventsController::getRouterCallback($this->server), ...$middlewares);
        $logHandler = stackMiddleware(LogController::getRouterCallback($this->server), ...$middlewares);

        foreach (['GET', 'POST'] as $method) {
            $this->router->addRoute($method, '/api/{method}[/]', $apiHandler);
            $this->router->addRoute($method, '/api/{session:.*?[^/]}/{method}[/]', $apiHandler);

            $this->router->addRoute($method, '/system/{method}[/]', $systemApiHandler);
        }

        $this->router->addRoute('GET', '/events[/]', $eventsHandler);
        $this->router->addRoute('GET', '/events/{session:.*?[^/]}[/]', $eventsHandler);

        $this->router->addRoute('GET', '/log[/]', $logHandler);
        $this->router->addRoute('GET', '/log/{level:.*?[^/]}[/]', $logHandler);
    }

    private static function withResponseTimeout(RequestHandler $handler, float $seconds = 10): ClosureRequestHandler
    {
        return new ClosureRequestHandler(static function (Request $request) use ($handler, $seconds): Response {
            $cancellation = new DeferredCancellation;
            $request->setAttribute(Cancellation::class, $cancellation->getCancellation());
            $deadline = new TimeoutCancellation($seconds);
            $pending = async($handler->handleRequest(...), $request);
            try {
                $response = $pending->await($deadline);
                $deadline->throwIfRequested();
            } catch (CancelledException $error) {
                if (!$deadline->isRequested()) {
                    throw $error;
                }
                $cancellation->cancel($error);
                $pending->map(static fn (Response $late) => $late->getBody()->close())->ignore();
                $response = ErrorResponses::get(HttpStatus::INTERNAL_SERVER_ERROR, 'API response timed out');
                if (str_starts_with($request->getProtocolVersion(), '1.')) {
                    $response->setHeader('Connection', 'close');
                }
                return $response;
            }
            $response->onDispose($cancellation->cancel(...));
            if ($request->getClient()->isClosed()) {
                $response->getBody()->close();
            }
            return $response;
        });
    }

}
