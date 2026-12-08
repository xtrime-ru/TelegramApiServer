<?php

namespace TelegramApiServer\Server;

use Amp\ByteStream\ReadableIterableStream;
use Amp\ByteStream\ReadableStream;
use Amp\ByteStream\WritableStream;
use Amp\DeferredCancellation;
use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Driver\Http1Driver;
use Amp\Http\Server\Driver\HttpDriver;
use Amp\Http\Server\Driver\HttpDriverFactory;
use Amp\Http\Server\ErrorHandler;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;

/** Keeps reading one chunk ahead so HTTP/1 disconnects are detected while a handler waits. */
final class ReadAheadHttpDriverFactory implements HttpDriverFactory
{
    public function __construct(private readonly HttpDriverFactory $factory)
    {
    }

    public function getApplicationLayerProtocols(): array
    {
        return $this->factory->getApplicationLayerProtocols();
    }

    public function createHttpDriver(RequestHandler $requestHandler, ErrorHandler $errorHandler, Client $client): HttpDriver
    {
        $disconnect = new DeferredCancellation;
        $onDisconnect = static function () use ($client, $disconnect): void {
            $client->close();
            $disconnect->cancel();
        };
        $client->onClose($onDisconnect);
        if ($client->isClosed()) {
            $onDisconnect();
        }

        $token = $disconnect->getCancellation();
        $handler = new ClosureRequestHandler(static function (Request $request) use ($requestHandler, $token): Response {
            if ($request->getProtocolVersion() !== '2') {
                $request->setCancellation($token);
            }
            $cancellation = $request->getCancellation();
            $cancellation->throwIfRequested();
            $response = $requestHandler->handleRequest($request);
            if ($cancellation->isRequested()) {
                $response->getBody()->close();
                $cancellation->throwIfRequested();
            }
            return $response;
        });
        $driver = $this->factory->createHttpDriver($handler, $errorHandler, $client);
        if (!$driver instanceof Http1Driver) {
            return $driver;
        }

        return new class ($driver) implements HttpDriver {
            public function __construct(private readonly HttpDriver $driver)
            {
            }

            public function getApplicationLayerProtocols(): array
            {
                return $this->driver->getApplicationLayerProtocols();
            }

            public function getPendingRequestCount(): int
            {
                return $this->driver->getPendingRequestCount();
            }

            public function stop(): void
            {
                $this->driver->stop();
            }

            public function handleClient(Client $client, ReadableStream $readableStream, WritableStream $writableStream): void
            {
                $input = new ReadableIterableStream((static function () use ($readableStream): \Generator {
                    while (($chunk = $readableStream->read()) !== null) {
                        yield $chunk;
                    }
                })());
                try {
                    $this->driver->handleClient($client, $input, $writableStream);
                } finally {
                    $client->close();
                    $input->close();
                }
            }
        };
    }
}
