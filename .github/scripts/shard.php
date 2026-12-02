<?php

declare(strict_types=1);

// Writes phpunit.shard.xml: phpunit.xml with the Unit and Feature suites replaced by the test files of one shard.
//
// usage: php .github/scripts/shard.php <shard, from 1> <shards>
//
// Every test file under tests/Unit and tests/Feature lands in exactly one shard, so a new file is run without
// anyone listing it. .github/test-weights.json (seconds a file took in a full run) only balances the shards: a file
// missing from it gets DEFAULT_WEIGHT. Greedy: heaviest file first, onto the lightest shard.

const DEFAULT_WEIGHT = 10;

[$script, $shard, $shards] = $argv + [null, null, null];

if (! ctype_digit((string) $shard) || ! ctype_digit((string) $shards) || $shard < 1 || $shard > $shards) {
    fwrite(STDERR, "usage: php .github/scripts/shard.php <shard from 1> <shards>\n");
    exit(2);
}

$root = dirname(__DIR__, 2);
$weights = json_decode((string) file_get_contents($root.'/.github/test-weights.json'), true, flags: JSON_THROW_ON_ERROR);

$files = [];
foreach (['tests/Unit', 'tests/Feature'] as $dir) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$dir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (str_ends_with($file->getFilename(), 'Test.php')) {
            $files[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }
}
sort($files);

usort($files, fn (string $a, string $b): int => [$weights[$b] ?? DEFAULT_WEIGHT, $a] <=> [$weights[$a] ?? DEFAULT_WEIGHT, $b]);

$loads = array_fill(1, (int) $shards, 0);
$assigned = array_fill(1, (int) $shards, []);
foreach ($files as $file) {
    $lightest = array_search(min($loads), $loads, true);
    $loads[$lightest] += $weights[$file] ?? DEFAULT_WEIGHT;
    $assigned[$lightest][] = $file;
}

$mine = $assigned[(int) $shard];
sort($mine);

$config = new DOMDocument;
$config->preserveWhiteSpace = true;
$config->load($root.'/phpunit.xml');

$suites = $config->getElementsByTagName('testsuites')->item(0);
foreach (iterator_to_array($suites->getElementsByTagName('testsuite')) as $suite) {
    if (in_array($suite->getAttribute('name'), ['Unit', 'Feature'], true)) {
        $suites->removeChild($suite);
    }
}
$suite = $config->createElement('testsuite');
$suite->setAttribute('name', 'Shard');
foreach ($mine as $file) {
    $suite->appendChild($config->createElement('file', $file));
}
$suites->insertBefore($suite, $suites->firstChild);
$config->documentElement->setAttribute('defaultTestSuite', 'Shard');
$config->save($root.'/phpunit.shard.xml');

echo sprintf("shard %d of %d: %d files, about %d s (loads: %s)\n", $shard, $shards, count($mine), $loads[(int) $shard], implode(', ', $loads));
