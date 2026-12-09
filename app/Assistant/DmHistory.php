<?php

declare(strict_types=1);

namespace App\Assistant;

use Psr\Http\Message\ResponseInterface;
use React\EventLoop\Loop;
use React\Http\Browser;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use RuntimeException;
use Throwable;

use function React\Promise\reject;

final class DmHistory
{
    public const string API = 'https://discord.com/api/v10';

    public const int PAGE = 100;

    private const int MAX_WAITS = 3;

    private const float MAX_WAIT_SECONDS = 10.0;

    private const float TIMEOUT = 15.0;

    public function __construct(private readonly string $token, private readonly string $api = self::API)
    {
    }

    /**
     * @return PromiseInterface<string> The id of the DM channel with this person; asking for it sends nothing.
     */
    public function channel(string $userId): PromiseInterface
    {
        return $this->call('POST', '/users/@me/channels', json_encode(['recipient_id' => $userId], JSON_THROW_ON_ERROR))
            ->then(fn (mixed $channel) => is_array($channel) && is_string($channel['id'] ?? null)
                ? $channel['id']
                : throw new RuntimeException('Discord did not answer with a channel.'));
    }

    /**
     * @return PromiseInterface<list<array<string, mixed>>> One page of messages, newest first, older than $before when given.
     */
    public function page(string $channelId, ?string $before = null): PromiseInterface
    {
        $query = 'limit=' . self::PAGE . ($before === null ? '' : "&before={$before}");

        return $this->call('GET', "/channels/{$channelId}/messages?{$query}")
            ->then(fn (mixed $messages) => is_array($messages) ? array_values(array_filter($messages, is_array(...))) : throw new RuntimeException('Discord did not answer with messages.'));
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function message(string $channelId, string $messageId): PromiseInterface
    {
        return $this->call('GET', "/channels/{$channelId}/messages/{$messageId}")
            ->then(fn (mixed $message) => is_array($message) ? $message : throw new RuntimeException('Discord did not answer with a message.'));
    }

    /**
     * @return PromiseInterface<mixed>
     */
    private function call(string $method, string $path, string $body = '', int $waits = 0): PromiseInterface
    {
        $headers = ['Authorization' => "Bot {$this->token}", 'User-Agent' => 'DiscordBot (backfill, 1)'];

        if ($method === 'POST') {
            $headers['Content-Type'] = 'application/json';
        }

        try {
            $browser = (new Browser())->withFollowRedirects(false)->withRejectErrorResponse(false)->withTimeout(self::TIMEOUT);
            $request = $method === 'POST' ? $browser->post($this->api . $path, $headers, $body) : $browser->get($this->api . $path, $headers);
        } catch (Throwable $e) {
            return reject(new RuntimeException('Discord could not be called.', previous: $e));
        }

        return $request->then(function (ResponseInterface $response) use ($method, $path, $body, $waits) {
            $status = $response->getStatusCode();
            $decoded = json_decode((string) $response->getBody(), true);

            if ($status === 429 && $waits < self::MAX_WAITS) {
                $after = is_array($decoded) && is_numeric($decoded['retry_after'] ?? null) ? min((float) $decoded['retry_after'], self::MAX_WAIT_SECONDS) : 1.0;
                $later = new Deferred();
                Loop::addTimer($after, fn () => $later->resolve(null));

                return $later->promise()->then(fn () => $this->call($method, $path, $body, $waits + 1));
            }

            if ($status < 200 || $status > 299) {
                throw new RuntimeException("Discord answered HTTP status {$status}.");
            }

            return $decoded;
        });
    }
}
