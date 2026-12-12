<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use App\Playtest\ChannelReader;
use Dotenv\Dotenv;

Dotenv::createImmutable(__DIR__)->safeLoad();

$setting = fn (string $name): string => trim((string) ($_ENV[$name] ?? ''));

$get = function (string $url, array $headers): array {
    $body = @file_get_contents($url, false, stream_context_create(['http' => [
        'method' => 'GET',
        'header' => implode("\r\n", $headers),
        'ignore_errors' => true,
        'timeout' => 20,
    ]]));
    $status = preg_match('~^HTTP/\S+ (\d{3})~', http_get_last_response_headers()[0] ?? '', $found) === 1 ? (int) $found[1] : 0;

    return ['status' => $status, 'body' => (string) $body];
};

$staff = array_values(array_filter(array_map(
    'trim',
    explode(',', $setting('SKY_DISCORD_ID') . ',' . $setting('PLAYTEST_STAFF_IDS')),
)));

$options = getopt('', ['after:', 'staff:']);
$staff = [...$staff, ...array_values(array_filter(explode(',', (string) ($options['staff'] ?? ''))))];
$reader = new ChannelReader($setting('DISCORD_TOKEN'), $get, $staff, $setting('SKY_DISCORD_ID'));
$result = $reader->read($setting('PLAYTEST_CHANNEL_ID'), (string) ($options['after'] ?? ''));

echo json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), "\n";

exit(isset($result['error']) ? 1 : 0);
