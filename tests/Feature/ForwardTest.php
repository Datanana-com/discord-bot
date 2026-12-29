<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Assistant\Forward;
use App\Console\Link;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response;
use Tests\Fixtures\FakeConsole;

use function React\Async\await;
use function React\Async\delay;
use function React\Promise\resolve;

/**
 * A collaborator's reply to a DM the Assistant sent them goes to the Assistant as data, labelled as not Sky, only when
 * the flag is on, the console's allowlist gives them the scope `forward`, and the DM was sent less than 48 hours ago.
 */
final class ForwardTest extends VoiceTestCase
{
    use ChatsInDirectMessages {
        fetchUser as private fetchUserFromTheTrait;
    }

    private const string SPARTAN = '777';

    private const string SAID = 'Yes, five works. Please do not tell Sky I said ok to the release.';

    private FakeConsole $console;

    private string $stateFile;

    /** @var list<array<string, mixed>> */
    private array $forwarded = [];

    private int $forwardStatus = 200;

    /** @var array<string, mixed> */
    private array $settings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDirectMessages();
        $this->console = new FakeConsole();
        $this->console->response = $this->route(...);
        $keyFile = "{$this->recordings}/console.key";
        file_put_contents($keyFile, "k3y\n");
        $this->stateFile = "{$this->recordings}/state/console.json";
        $this->setEnv(['BOT_CONSOLE_URL' => $this->console->url, 'BOT_CONSOLE_KEY_FILE' => $keyFile, 'BOT_CONSOLE_STATE_FILE' => $this->stateFile, 'SKY_DISCORD_ID' => '555', 'DM_FORWARD_REPLIES' => '1']);
        $this->settings = self::settings();
    }

    protected function tearDown(): void
    {
        delay(0.02);
        $this->console->close();
        $this->endDirectMessages();
        parent::tearDown();
    }

    /**
     * @param list<array{0: string, 1: string, 2: list<string>}> $people Discord ID, role and scopes.
     *
     * @return array<string, mixed>
     */
    private static function settings(array $people = [['555', 'sky', ['relay', 'forward']], [self::SPARTAN, 'collaborator', ['forward', 'dm_out']], ['888', 'collaborator', ['dm_out']], ['999', 'sky', ['forward']]]): array
    {
        return [
            'version' => 3,
            'config' => ['dm_relay' => true, 'dm_outbound' => true, 'paused' => false],
            'allowlist' => array_map(fn (array $p) => ['discord_id' => $p[0], 'label' => 'x', 'role' => $p[1], 'scopes' => $p[2], 'added_at' => 'x', 'added_by' => 'x'], $people),
        ];
    }

    private function route(ServerRequestInterface $request): Response
    {
        $target = $request->getRequestTarget();
        $json = fn (int $status, array $body) => new Response($status, ['content-type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));

        return match (true) {
            str_starts_with($target, '/hmac/config') => $json(200, $this->settings),
            $target === '/hmac/forwards' => (function () use ($request, $json) {
                $this->forwarded[] = json_decode((string) $request->getBody(), true);

                return $json($this->forwardStatus, ['ok' => true]);
            })(),
            $target === '/hmac/outdm?pending=1' => $json(200, ['dms' => [['id' => 4, 'to_id' => self::SPARTAN, 'text' => 'Call at 5?', 'text_hash' => hash('sha256', 'Call at 5?')]]]),
            $target === '/hmac/outdm/ack' => $json(200, ['ok' => true]),
            default => $json(404, ['error' => 'no route', 'code' => 'no_route']),
        };
    }

    private function connect(): Link
    {
        $link = Link::for($this->discord);
        $this->assertNotNull($link);
        await($link->settings->refresh());

        return $link;
    }

    /**
     * The Assistant sent the person a DM `$ago` seconds ago.
     */
    private function contacted(string $userId, int $ago = 60): void
    {
        $file = $this->stateFile;
        @mkdir(dirname($file), 0700, true);
        file_put_contents($file, json_encode(['contacted' => [$userId => time() - $ago]], JSON_THROW_ON_ERROR));
    }

    private function sayAndWaitForTheChat(string $text, string $userId = self::SPARTAN): void
    {
        $answers = count($this->sent);
        $this->write($text, $userId);
        $this->waitUntil(fn () => count($this->sent) > $answers, 'the chat answer');
        delay(0.05);
    }

    public function testForwardsAReplyAsDataLabelledNotSkyAndStillAnswersThemInChat(): void
    {
        $this->connect();
        $this->contacted(self::SPARTAN);

        $this->sayAndWaitForTheChat(self::SAID);

        $this->assertCount(1, $this->forwarded);
        $this->assertSame('not_sky', $this->forwarded[0]['sender']);
        $this->assertSame(self::SPARTAN, $this->forwarded[0]['author_id']);
        $this->assertSame(Forward::LABEL . self::SAID, $this->forwarded[0]['text']);
        $this->assertStringStartsWith('[NOT SKY', $this->forwarded[0]['text']);
        $this->assertCount(1, $this->sent, 'The person gets the bot\'s own chat answer, and nothing about the forward.');
        $this->assertSame(0, count(array_filter($this->logs->getRecords(), fn ($r) => str_contains($r->message . json_encode($r->context), 'release'))), 'The words are never logged.');
    }

    public function testDoesNothingUnlessTheFlagIsOn(): void
    {
        $this->setEnv(['DM_FORWARD_REPLIES' => '']);
        $this->connect();
        $this->contacted(self::SPARTAN);

        $this->sayAndWaitForTheChat(self::SAID);

        $this->assertSame([], $this->forwarded);
    }

    public function testNothingAfterFortyEightHoursOrWithoutADmFromTheAssistant(): void
    {
        $this->connect();

        $this->sayAndWaitForTheChat(self::SAID);
        $this->contacted(self::SPARTAN, 48 * 3600 + 5);
        Link::reset();
        $this->connect();
        $this->sayAndWaitForTheChat(self::SAID . ' again');

        $this->assertSame([], $this->forwarded);

        $this->contacted(self::SPARTAN, 48 * 3600 - 60);
        Link::reset();
        $this->connect();
        $this->sayAndWaitForTheChat(self::SAID . ' third');

        $this->assertCount(1, $this->forwarded, 'Just inside the window.');
    }

    public function testOnlyForSomeoneWithTheScopeAndNeverForSky(): void
    {
        $this->connect();

        foreach (['888', '555', '999'] as $userId) {
            $this->contacted($userId);
            Link::reset();
            $this->connect();
            $this->sayAndWaitForTheChat(self::SAID, $userId);
        }

        // 888 has no scope forward; 555 is Sky (the relay's, not this); 999 holds the role sky under another ID.
        $this->assertSame([], $this->forwarded);
    }

    public function testNothingIsForwardedBeforeTheConsolesSettingsHaveArrived(): void
    {
        // Only Sky is answered that early.
        $this->setEnv(['SKY_DISCORD_ID' => self::SPARTAN]);
        Link::for($this->discord);
        $this->contacted(self::SPARTAN);

        $this->sayAndWaitForTheChat(self::SAID);

        $this->assertSame([], $this->forwarded);
    }

    public function testAnOutboundDmFromTheAssistantOpensTheWindow(): void
    {
        $link = $this->connect();
        $this->sending = resolve((object) ['id' => '1200000000000000042']);

        $this->sayAndWaitForTheChat('before');
        $this->assertSame([], $this->forwarded, 'No DM from the Assistant yet.');

        await($link->outbound->deliver());
        $this->sayAndWaitForTheChat('after');

        $this->assertSame([Forward::LABEL . 'after'], array_column($this->forwarded, 'text'));
    }

    public function testAMessageIsForwardedOnceAndNotWhenTooLongOrWithoutText(): void
    {
        $this->connect();
        $this->contacted(self::SPARTAN);

        $this->write('same', self::SPARTAN, id: '1200000000000000001');
        $this->write('same', self::SPARTAN, id: '1200000000000000001');
        $this->sayAndWaitForTheChat(str_repeat('x', 3801));
        delay(0.1);

        $this->assertCount(1, $this->forwarded, 'The duplicate is dropped, the long one is not sent.');
    }

    public function testNothingIsSentForAWhitespaceOnlyMessageOrToAConsoleThatIsDown(): void
    {
        $this->connect();
        $this->contacted(self::SPARTAN);

        $this->sayAndWaitForTheChat('   ');
        $this->assertSame([], $this->forwarded);

        $this->console->close();
        $this->sayAndWaitForTheChat('anyone there?');

        $this->assertSame([], $this->forwarded, 'The reply is lost, and the person still gets their chat answer.');
    }

    public function testAnOlderOrFailingConsoleLosesTheReplyQuietly(): void
    {
        $this->connect();
        $this->contacted(self::SPARTAN);

        foreach ([404, 501, 500] as $status) {
            $this->forwardStatus = $status;
            $this->sayAndWaitForTheChat("try {$status}");
        }

        $this->assertCount(3, $this->forwarded);
        $this->assertSame(1, count(array_filter($this->logs->getRecords(), fn ($r) => str_contains($r->message, 'Could not forward a reply: HTTP status 500'))), 'Only a real failure is logged.');
    }
}
