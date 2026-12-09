<?php

declare(strict_types=1);

require_once 'bootstrap.php';

use App\Assistant\Backfill;
use App\Assistant\DmHistory;
use App\Console\Client;
use React\EventLoop\Loop;

use function React\Async\await;

$options = getopt('', ['person:', 'since:', 'until:', 'all', 'file:', 'help']);
$person = $options['person'] ?? null;
$since = $options['since'] ?? null;

if (isset($options['help']) || ! is_string($person) || (! is_string($since) && ! isset($options['file']))) {
    fwrite(STDERR, "Usage: php backfill.php --person <id|label> --since YYYY-MM-DD [--until YYYY-MM-DD] [--all]\n"
        . "       php backfill.php --person <id|label> --file <messageId>[,<messageId>...]\n"
        . "Lists the person's DM messages to the bot that are not on the to-do list (nothing is filed), or files the ones named.\n");
    exit(isset($options['help']) ? 0 : 2);
}

$log = function (string $level, string $message, array $context = []): void {
    fwrite(STDERR, "[{$level}] {$message} " . ($context === [] ? '' : json_encode($context)) . "\n");
};
$console = Client::fromEnv($log);

if (! $console->configured()) {
    fwrite(STDERR, "The console is not set up: BOT_CONSOLE_URL and BOT_CONSOLE_KEY_FILE are needed.\n");
    exit(1);
}

$token = (string) env('DISCORD_TOKEN', '');

if ($token === '') {
    fwrite(STDERR, "DISCORD_TOKEN is not set.\n");
    exit(1);
}

$backfill = new Backfill($console, new DmHistory($token), $log);

try {
    if (isset($options['file'])) {
        $ids = array_values(array_filter(array_map('trim', explode(',', (string) $options['file'])), fn (string $id) => $id !== ''));

        foreach (await($backfill->file($person, $ids)) as $line) {
            echo "{$line['id']}  {$line['result']}\n";
        }

        exit(0);
    }

    $from = new DateTimeImmutable($since . ' 00:00:00 UTC');
    $to = isset($options['until']) ? new DateTimeImmutable($options['until'] . ' 00:00:00 UTC') : new DateTimeImmutable('tomorrow UTC');
    $found = await($backfill->scan($person, $from, $to, isset($options['all'])));

    echo "Person {$found['person']}, DM channel {$found['channel']}: read {$found['read']} messages from {$from->format('Y-m-d')} to {$to->format('Y-m-d')} (UTC), {$found['filed']} already filed, " . count($found['rows']) . " listed.\n";

    foreach ($found['rows'] as $row) {
        echo "{$row['id']}  {$row['at']}  " . ($row['likely'] ? 'likely' : 'other ') . "  {$row['length']} chars  {$row['preview']}\n";
    }

    echo "Nothing was filed. To file: php backfill.php --person {$person} --file <messageId>[,<messageId>...]\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Failed: ' . $e->getMessage() . "\n");
    exit(1);
}

Loop::stop();
