<?php

declare(strict_types=1);

namespace Tests\Unit\Playtest;

use App\Playtest\ChannelReader;
use Closure;
use PHPUnit\Framework\TestCase;

final class ChannelReaderTest extends TestCase
{
    private const string CHANNEL = '111111111111111111';

    private const string GUILD = '222222222222222222';

    private const string SKY = '333333333333333333';

    private const int NOW_MS = 1800000000000;

    /** @var list<string> */
    private array $asked = [];

    public function testWithoutAChannelIdTheOneChannelOfThatNameInOurServerIsRead(): void
    {
        $result = $this->discord($this->server([
            '/users/@me/guilds' => [['id' => '600000000000000000'], ['id' => self::GUILD]],
            '/guilds/600000000000000000/channels' => [$this->channel('700000000000000000', 'buddy-playtest')],
            '/guilds/600000000000000000/members/' . self::SKY => 404,
            '/guilds/' . self::GUILD . '/channels' => [$this->channel('700000000000000001', 'general'), $this->channel(self::CHANNEL, 'buddy-playtest'), $this->channel('700000000000000002', 'buddy-playtest', 2)],
            '/channels/' . self::CHANNEL . '/messages?after=0&limit=100' => [$this->row('900000000000000001', 'a report')],
        ]))->read('', '');

        $this->assertSame(self::CHANNEL, $result['channel_id']);
        $this->assertSame(self::GUILD, $result['guild_id']);
        $this->assertSame(['a report'], array_column($result['messages'], 'text'));
        $this->assertStringNotContainsString('/channels/700000000000000000', implode(' ', $this->asked), 'a server without Sky is never read');
    }

    public function testWithNoSuchChannelItStaysOffAndSaysWhy(): void
    {
        $result = $this->discord($this->server([
            '/users/@me/guilds' => [['id' => self::GUILD]],
            '/guilds/' . self::GUILD . '/channels' => [$this->channel(self::CHANNEL, 'buddy-playtest-old')],
        ]))->read('', '');

        $this->assertSame(['enabled' => false, 'reason' => 'channel not found: no text channel named buddy-playtest'], $result);
    }

    public function testWithTwoSuchChannelsItStaysOff(): void
    {
        $result = $this->discord($this->server([
            '/users/@me/guilds' => [['id' => self::GUILD]],
            '/guilds/' . self::GUILD . '/channels' => [$this->channel(self::CHANNEL, 'buddy-playtest'), $this->channel('700000000000000001', 'buddy-playtest')],
        ]))->read('', '');

        $this->assertSame(['enabled' => false, 'reason' => 'channel not found: more than one channel named buddy-playtest'], $result);
    }

    public function testALookupDiscordRefusesGivesTheStatus(): void
    {
        $result = $this->discord($this->server(['/users/@me/guilds' => 401]))->read('', '');

        $this->assertSame(['enabled' => false, 'reason' => 'channel lookup failed: http_401'], $result);
    }

    public function testWithoutSkysIdNoServerIsSearched(): void
    {
        $reader = new ChannelReader('token', fn () => $this->fail('asked without knowing our server'));

        $this->assertStringContainsString('SKY_DISCORD_ID', $reader->read('', '')['reason']);
    }

    public function testThreadsOfTheChannelAreReadToo(): void
    {
        $result = $this->discord($this->server([
            '/channels/' . self::CHANNEL . '/messages?after=900000000000000000&limit=100' => [$this->row('900000000000000001', 'shop is stuck')],
            '/guilds/' . self::GUILD . '/threads/active' => ['threads' => [
                $this->thread('900000000000000001', '900000000000000003'),
                $this->thread('910000000000000000', '910000000000000001', self::GUILD),
                $this->thread('920000000000000000', '920000000000000001', self::CHANNEL, 12),
                $this->thread('800000000000000000', '850000000000000000'),
            ]],
            '/channels/' . self::CHANNEL . '/threads/archived/public?limit=100' => ['threads' => [$this->thread('890000000000000000', '900000000000000002')], 'has_more' => false],
            '/channels/900000000000000001/messages?after=900000000000000000&limit=100' => [
                $this->row('900000000000000003', 'seen, thanks', ['author' => ['id' => self::SKY]]),
                $this->row('900000000000000001', 'starter', ['type' => 21]),
            ],
            '/channels/890000000000000000/messages?after=900000000000000000&limit=100' => [$this->row('900000000000000002', 'still crashing')],
        ]))->read(self::CHANNEL, '900000000000000000');

        $this->assertSame(['shop is stuck', 'still crashing', 'seen, thanks'], array_column($result['messages'], 'text'));
        $this->assertSame([null, '890000000000000000', '900000000000000001'], array_column($result['messages'], 'thread_id'));
        $this->assertSame([null, '890000000000000000', '900000000000000001'], array_column($result['messages'], 'reply_to'));
        $this->assertSame([false, false, true], array_column($result['messages'], 'staff'));
        $this->assertSame('900000000000000003', $result['cursor']);
        $asked = implode(' ', $this->asked);

        foreach (['910000000000000000', '920000000000000000', '800000000000000000'] as $skipped) {
            $this->assertStringNotContainsString("/channels/{$skipped}/", $asked);
        }
    }

    public function testArchivedThreadsAreFollowedOnlyBackToTheCursor(): void
    {
        $after = (string) ((1700000000000 - 1420070400000) << 22);
        $new = $this->thread('890000000000000000', '1500000000000000000', self::CHANNEL, 11, '2023-11-15T00:00:00+00:00');
        $old = $this->thread('880000000000000000', '1500000000000000000', self::CHANNEL, 11, '2023-11-01T00:00:00+00:00');

        $this->discord($this->server([
            '/channels/' . self::CHANNEL . '/threads/archived/public?limit=100' => ['threads' => [$new], 'has_more' => true],
            '/channels/' . self::CHANNEL . '/threads/archived/public?limit=100&before=2023-11-15T00%3A00%3A00%2B00%3A00' => ['threads' => [$old], 'has_more' => true],
        ]))->read(self::CHANNEL, $after);

        $asked = implode(' ', $this->asked);
        $this->assertStringContainsString('/channels/890000000000000000/messages', $asked);
        $this->assertStringNotContainsString('/channels/880000000000000000/', $asked);
        $this->assertSame(2, substr_count($asked, '/threads/archived/public'));
    }

    public function testAMessageWrittenWhileReadingWaitsForTheNextRun(): void
    {
        $late = (string) (((self::NOW_MS - 1000) - 1420070400000) << 22);

        $result = $this->reader([[$this->row('900000000000000001', 'old'), $this->row($late, 'just now')]])->read(self::CHANNEL, '');

        $this->assertSame(['old'], array_column($result['messages'], 'text'));
        $this->assertSame('900000000000000001', $result['cursor']);
    }

    public function testACutShortSourceHoldsBackWhatTheOthersSaidLater(): void
    {
        $answers = ['/guilds/' . self::GUILD . '/threads/active' => ['threads' => [$this->thread('890000000000000000', '950000000000000000')]]];

        for ($page = 0; $page < 5; $page++) {
            $from = $page === 0 ? '0' : (string) (900000000000000000 + $page * 100);
            $answers['/channels/' . self::CHANNEL . "/messages?after={$from}&limit=100"] = array_map(fn (int $i) => $this->row((string) (900000000000000000 + $page * 100 + $i), 'x'), range(1, 100));
        }

        $answers['/channels/890000000000000000/messages?after=0&limit=100'] = [$this->row('950000000000000000', 'in a thread')];

        $result = $this->discord($this->server($answers))->read(self::CHANNEL, '');

        $this->assertTrue($result['has_more']);
        $this->assertSame('900000000000000500', $result['cursor']);
        $this->assertNotContains('in a thread', array_column($result['messages'], 'text'));
    }

    public function testAThreadDeletedWhileReadingIsSkippedButARefusedOneIsAnError(): void
    {
        $answers = fn (int $status) => [
            '/channels/' . self::CHANNEL . '/messages?after=0&limit=100' => [$this->row('900000000000000001', 'a report')],
            '/guilds/' . self::GUILD . '/threads/active' => ['threads' => [$this->thread('890000000000000000', '950000000000000000')]],
            '/channels/890000000000000000/messages?after=0&limit=100' => $status,
        ];

        $this->assertCount(1, $this->discord($this->server($answers(404)))->read(self::CHANNEL, '')['messages']);
        $this->assertSame('http_403', $this->discord($this->server($answers(403)))->read(self::CHANNEL, '')['error']);
    }

    public function testBeingToldToSlowDownItWaitsAndAsksAgain(): void
    {
        $waited = [];
        $limited = 1;
        $server = $this->server([]);
        $reader = new ChannelReader('token', function (string $url) use (&$limited, $server) {
            return $limited-- > 0 ? ['status' => 429, 'body' => '{"retry_after":2.5}'] : $server($url);
        }, nowMs: self::NOW_MS, wait: function (float $seconds) use (&$waited) {
            $waited[] = $seconds;
        });

        $this->assertArrayNotHasKey('error', $reader->read(self::CHANNEL, ''));
        $this->assertSame([2.5], $waited);
    }

    public function testAChannelIdThatIsNotAnIdIsRefusedBeforeAnyRequest(): void
    {
        $result = $this->reader([])->read('../users/@me', '');

        $this->assertSame('bad_channel_id', $result['error']);
        $this->assertSame([], $this->asked);
    }

    public function testWithoutATokenItAsksNothing(): void
    {
        $reader = new ChannelReader('', fn () => $this->fail('asked without a token'));

        $this->assertSame('no_token', $reader->read(self::CHANNEL, '')['error']);
    }

    public function testItReturnsWhatPeopleWroteOldestFirstAndNeverWhoTheyAre(): void
    {
        $result = $this->reader([[
            $this->row('900000000000000003', 'Game crashed', ['attachments' => [['url' => 'https://cdn.example/x.png']]]),
            $this->row('900000000000000002', 'Try restarting', ['author' => ['id' => self::SKY, 'username' => 'sky'], 'type' => 19, 'message_reference' => ['message_id' => '900000000000000001']]),
            $this->row('900000000000000001', 'Where is my pet?'),
        ]])->read(self::CHANNEL, '800000000000000000');

        $this->assertSame(['900000000000000001', '900000000000000002', '900000000000000003'], array_column($result['messages'], 'id'));
        $this->assertSame([false, true, false], array_column($result['messages'], 'staff'));
        $this->assertSame('900000000000000001', $result['messages'][1]['reply_to']);
        $this->assertSame(1, $result['messages'][2]['attachments']);
        $this->assertSame('900000000000000003', $result['cursor']);
        $this->assertSame(self::GUILD, $result['guild_id']);
        $this->assertStringContainsString('after=800000000000000000&limit=100', implode(' ', $this->asked));

        $out = json_encode($result);
        $this->assertStringNotContainsString('tester-name', $out);
        $this->assertStringNotContainsString('444444444444444444', $out);
        $this->assertStringNotContainsString(self::SKY, $out);
        $this->assertStringNotContainsString('cdn.example', $out);
    }

    public function testBotAndSystemMessagesAreSkippedButStillMoveTheCursor(): void
    {
        $result = $this->reader([[
            $this->row('900000000000000001', 'a report'),
            $this->row('900000000000000002', 'beep', ['author' => ['id' => '555555555555555555', 'bot' => true]]),
            $this->row('900000000000000003', '', ['type' => 7]),
        ]])->read(self::CHANNEL, '');

        $this->assertSame(['900000000000000001'], array_column($result['messages'], 'id'));
        $this->assertSame('900000000000000003', $result['cursor']);
    }

    public function testAFullPageIsFollowedByTheNextOne(): void
    {
        $first = array_map(fn (int $i) => $this->row((string) (900000000000000000 + $i), "m{$i}"), range(1, 100));

        $result = $this->reader([$first, [$this->row('900000000000000101', 'last')]])->read(self::CHANNEL, '');

        $this->assertCount(101, $result['messages']);
        $this->assertFalse($result['has_more']);
        $this->assertStringContainsString('after=900000000000000100&', implode(' ', $this->asked));
    }

    public function testItStopsAfterFivePagesAndSaysThereIsMore(): void
    {
        $pages = [];

        for ($page = 0; $page < 6; $page++) {
            $pages[] = array_map(fn (int $i) => $this->row((string) (900000000000000000 + $page * 100 + $i), 'x'), range(1, 100));
        }

        $result = $this->reader($pages)->read(self::CHANNEL, '');

        $this->assertCount(500, $result['messages']);
        $this->assertTrue($result['has_more']);
    }

    public function testEmptyTextEverywhereMeansTheMessageContentIntentIsOff(): void
    {
        $result = $this->reader([[$this->row('900000000000000001', ''), $this->row('900000000000000002', '')]])->read(self::CHANNEL, '');

        $this->assertSame(['enabled' => true, 'error' => 'content_hidden'], $result);
    }

    public function testARefusalGivesTheStatusAndNoCursorToMoveTo(): void
    {
        $reader = new ChannelReader('token', fn () => ['status' => 403, 'body' => '{"message":"Missing Access"}']);

        $this->assertSame(['enabled' => true, 'error' => 'http_403'], $reader->read(self::CHANNEL, ''));
    }

    public function testAnAnswerThatIsNotJsonIsAnError(): void
    {
        $reader = new ChannelReader('token', fn () => ['status' => 200, 'body' => '<html>']);

        $this->assertSame('bad_answer', $reader->read(self::CHANNEL, '')['error']);
    }

    public function testAFailureWhileListingMessagesIsAnError(): void
    {
        $reader = new ChannelReader('token', fn (string $url) => str_contains($url, '/messages')
            ? ['status' => 500, 'body' => '']
            : ['status' => 200, 'body' => '{"guild_id":"1"}']);

        $this->assertSame('http_500', $reader->read(self::CHANNEL, '')['error']);
    }

    /**
     * @param array<string, mixed> $more
     *
     * @return array<string, mixed>
     */
    private function row(string $id, string $content, array $more = []): array
    {
        return $more + [
            'id' => $id,
            'type' => 0,
            'content' => $content,
            'timestamp' => '2027-01-05T10:00:00+00:00',
            'author' => ['id' => '444444444444444444', 'username' => 'tester-name'],
        ];
    }

    /**
     * @param list<list<array<string, mixed>>> $pages
     */
    private function reader(array $pages): ChannelReader
    {
        return $this->discord(function (string $url) use (&$pages) {
            $body = str_contains($url, '/messages') ? (array_shift($pages) ?? []) : ['guild_id' => self::GUILD];

            return ['status' => 200, 'body' => json_encode($body)];
        });
    }

    private function discord(Closure $answer): ChannelReader
    {
        return new ChannelReader('token', function (string $url) use ($answer) {
            $this->asked[] = $url;

            return $answer($url);
        }, [self::SKY], self::SKY, self::NOW_MS);
    }

    /**
     * @param array<string, int|array<array-key, mixed>> $answers path => body, or a status for a refusal
     */
    private function server(array $answers): Closure
    {
        $answers += ['/channels/' . self::CHANNEL => ['guild_id' => self::GUILD]];

        return function (string $url) use ($answers) {
            $path = substr($url, strlen('https://discord.com/api/v10'));
            $body = $answers[$path] ?? [];

            return is_int($body) ? ['status' => $body, 'body' => '{}'] : ['status' => 200, 'body' => json_encode($body)];
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function channel(string $id, string $name, int $type = 0): array
    {
        return ['id' => $id, 'name' => $name, 'type' => $type];
    }

    /**
     * @return array<string, mixed>
     */
    private function thread(string $id, string $last, string $parent = self::CHANNEL, int $type = 11, string $archived = '2027-01-05T10:00:00+00:00'): array
    {
        return ['id' => $id, 'type' => $type, 'parent_id' => $parent, 'last_message_id' => $last, 'thread_metadata' => ['archive_timestamp' => $archived]];
    }
}
