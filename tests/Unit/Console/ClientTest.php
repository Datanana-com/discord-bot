<?php

declare(strict_types=1);

namespace Tests\Unit\Console;

use App\Console\Client;
use App\Console\ConsoleUnreachableException;
use PHPUnit\Framework\TestCase;
use Throwable;

use function React\Async\await;

final class ClientTest extends TestCase
{
    private string $directory;

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/client-test-' . uniqid();
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->directory));
    }

    private function client(string $url, string $keyFile): Client
    {
        return new Client($url, $keyFile, function (string $level, string $message): void {
            $this->logged[] = "{$level}: {$message}";
        });
    }

    private function failure(callable $call): Throwable
    {
        try {
            await($call());
        } catch (Throwable $e) {
            return $e;
        }

        $this->fail('It did not fail.');
    }

    public function testIsNotConfiguredWithoutAnAddressOrAKeyAndSaysNothing(): void
    {
        file_put_contents("{$this->directory}/empty.key", " \n");
        file_put_contents("{$this->directory}/real.key", "k\n");

        $this->assertFalse($this->client('', "{$this->directory}/real.key")->configured());
        $this->assertFalse($this->client('http://127.0.0.1:1', '')->configured());
        $this->assertFalse($this->client('http://127.0.0.1:1', "{$this->directory}/missing.key")->configured());
        $this->assertFalse($this->client('http://127.0.0.1:1', "{$this->directory}/empty.key")->configured());
        $this->assertTrue($this->client('http://127.0.0.1:1', "{$this->directory}/real.key")->configured());
        $this->assertSame([], $this->logged);
    }

    public function testNothingIsSentWithoutAnAddress(): void
    {
        $client = $this->client('', "{$this->directory}/real.key");

        $this->assertInstanceOf(ConsoleUnreachableException::class, $this->failure(fn () => $client->get('/hmac/config')));
        $this->assertSame([], $this->logged);
    }

    public function testNothingIsSentWithoutAKeyAndTheLogSaysSoOnce(): void
    {
        $client = $this->client('http://127.0.0.1:1', "{$this->directory}/missing.key");

        $this->assertInstanceOf(ConsoleUnreachableException::class, $this->failure(fn () => $client->get('/hmac/config')));
        $this->assertInstanceOf(ConsoleUnreachableException::class, $this->failure(fn () => $client->post('/hmac/relays', [])));
        $this->assertSame(['warning: The console key file is missing, unreadable or empty.'], $this->logged);
    }

    public function testRefusesWhatCannotBeEncoded(): void
    {
        file_put_contents("{$this->directory}/real.key", "k\n");
        $client = $this->client('http://127.0.0.1:1', "{$this->directory}/real.key");

        $e = $this->failure(fn () => $client->post('/hmac/relays', ['text' => "\xB1\x31"]));

        $this->assertNotInstanceOf(ConsoleUnreachableException::class, $e);
        $this->assertSame('The request could not be encoded.', $e->getMessage());
    }

    public function testAnAddressThatCannotBeCalledIsAnUnreachableConsole(): void
    {
        file_put_contents("{$this->directory}/real.key", "k
");
        $client = $this->client('http://:', "{$this->directory}/real.key");

        $e = $this->failure(fn () => $client->get('/hmac/config'));

        $this->assertInstanceOf(ConsoleUnreachableException::class, $e);
    }
}
