<?php

declare(strict_types=1);

namespace Tests\Unit\Assistant;

use App\Assistant\Progress;
use App\Console\Client;
use App\Console\Settings;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response;
use RuntimeException;
use Tests\EventLoopInspector;
use Tests\Fixtures\FakeConsole;

use function React\Async\await;

/**
 * What Progress does when asking the console goes wrong in ways the feature tests cannot set up: the console gone, or
 * the bot's own code failing after the answer. Either way the person gets the ordinary chat, an empty block.
 */
final class ProgressFailureTest extends TestCase
{
    private FakeConsole $console;

    private string $keyFile;

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        $this->keyFile = sys_get_temp_dir() . '/progress-failure-' . uniqid() . '.key';
        file_put_contents($this->keyFile, "k\n");
        $this->console = new FakeConsole();
        $this->console->response = function (ServerRequestInterface $request): Response {
            $json = fn (array $body) => new Response(200, ['content-type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));

            return str_starts_with($request->getRequestTarget(), '/hmac/config')
                ? $json(['version' => 1, 'config' => ['dm_relay' => false], 'allowlist' => [['discord_id' => '555', 'label' => 'S', 'role' => 'collaborator', 'scopes' => ['progress']]]])
                : $json(['features' => [['name' => 'Buddy system', 'aliases' => [], 'status' => 'testing', 'summary' => 'In playtest.', 'done' => [], 'remaining' => [], 'updated' => '2026-12-02']]]);
        };
    }

    protected function tearDown(): void
    {
        $this->console->close();
        EventLoopInspector::settle();
        unlink($this->keyFile);
    }

    /**
     * @param (callable(string, string): void)|null $log
     */
    private function progress(?callable $log = null): Progress
    {
        $log ??= function (string $level, string $message): void {
            $this->logged[] = "{$level}: {$message}";
        };
        $client = new Client($this->console->url, $this->keyFile, $log);
        $settings = new Settings($client, $log);
        await($settings->refresh());

        return new Progress($client, $settings, fn (string $level, string $message, array $context = []) => $log($level, $message));
    }

    public function testAConsoleThatIsGoneIsNoBlockAndNoWarning(): void
    {
        $progress = $this->progress();
        $this->console->close();

        $this->assertSame('', await($progress->for('555')));
        $this->assertSame([], array_filter($this->logged, fn (string $line) => str_contains($line, 'Could not get progress')));
    }

    public function testAFailureAfterTheAnswerIsNoBlockAndIsWarnedAbout(): void
    {
        $log = function (string $level, string $message): void {
            if ($message === 'Gave progress to a DM') {
                throw new RuntimeException('the log is broken');
            }

            $this->logged[] = "{$level}: {$message}";
        };
        $progress = $this->progress($log);

        $this->assertSame('', await($progress->for('555')));
        $this->assertContains('warning: Could not get progress: RuntimeException', $this->logged);
    }
}
