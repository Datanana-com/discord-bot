<?php

declare(strict_types=1);

// Merges the coverage files the test shards wrote (--coverage-php) and prints the same text report
// `phpunit --coverage-text` prints for one run, so "Lines: 100.00%" is still read from the log.
//
// usage: php .github/scripts/merge-coverage.php <folder holding the .cov files> <number of files expected>

use SebastianBergmann\CodeCoverage\Report\Facade;
use SebastianBergmann\CodeCoverage\Serialization\Merger;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$files = glob(($argv[1] ?? '').'/*.cov') ?: [];
$expected = (int) ($argv[2] ?? 0);
if ($files === [] || count($files) !== $expected) {
    fwrite(STDERR, sprintf("Expected %d coverage files in '%s', found %d: a shard wrote none.\n", $expected, $argv[1] ?? '', count($files)));
    exit(1);
}

echo Facade::fromSerializedData((new Merger)->merge($files))->renderText(null);
