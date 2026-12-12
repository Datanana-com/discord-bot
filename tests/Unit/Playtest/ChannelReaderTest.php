<?php

declare(strict_types=1);

namespace Tests\Unit\Playtest;

use App\Playtest\ChannelReader;
use PHPUnit\Framework\TestCase;

final class ChannelReaderTest extends TestCase
{
    private const string CHANNEL = '111111111111111111';

    private const string GUILD = '222222222222222222';

    private const string SKY = '333333333333333333';

    /** @var list<string> */
    private array $asked = [];

    public function testWithoutAChannelItIsOffAndAsksDiscordNothing(): void
    {
        $this->assertSame(['enabled' => false], $this->reader([])->read('', ''));
        $this->assertSame([], $this->asked);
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
        $this->assertStringContainsString('after=800000000000000000&limit=100', $this->asked[1]);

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
        $this->assertStringContainsString('after=900000000000000100&', $this->asked[2]);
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
        return new ChannelReader('token', function (string $url) use (&$pages) {
            $this->asked[] = $url;
            $body = str_contains($url, '/messages') ? (array_shift($pages) ?? []) : ['guild_id' => self::GUILD];

            return ['status' => 200, 'body' => json_encode($body)];
        }, [self::SKY]);
    }
}
