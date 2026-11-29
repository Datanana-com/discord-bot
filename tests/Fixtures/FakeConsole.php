<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;
use React\Socket\ConnectionInterface;
use React\Socket\SocketServer;

/**
 * Stands in for the bot console: a web server on this machine that DM events are reported to.
 */
final class FakeConsole
{
    /** @var list<array{method: string, path: string, headers: array<string, string>, body: string}> What it got; header names are lower case. */
    public array $requests = [];

    /** What it answers with. */
    public ResponseInterface|Closure $response;

    /** Its address, as BOT_CONSOLE_URL. */
    public readonly string $url;

    private SocketServer $socket;

    /** @var list<ConnectionInterface> Closed with it: sockets left open stay in the event loop. */
    private array $connections = [];

    public function __construct()
    {
        $this->response = new Response(204);
        $server = new HttpServer(function (ServerRequestInterface $request): ResponseInterface|PromiseInterface {
            $this->requests[] = [
                'method' => $request->getMethod(),
                'path' => $request->getRequestTarget(),
                'headers' => array_map(fn (array $values) => $values[0], array_change_key_case($request->getHeaders(), CASE_LOWER)),
                'body' => (string) $request->getBody(),
            ];

            return $this->response instanceof Closure ? ($this->response)($request) : $this->response;
        });
        $this->socket = new SocketServer('127.0.0.1:0');
        $this->socket->on('connection', function (ConnectionInterface $connection) {
            $this->connections[] = $connection;
        });
        $server->listen($this->socket);
        $this->url = 'http://' . substr($this->socket->getAddress(), strlen('tcp://'));
    }

    public function close(): void
    {
        foreach ($this->connections as $connection) {
            $connection->close();
        }

        $this->socket->close();
    }
}
