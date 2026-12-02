<?php

declare(strict_types=1);

// Merges the coverage files the test shards wrote (--coverage-php) and prints the same text report
// `phpunit --coverage-text` prints for one run, so "Lines: 100.00%" is still read from the log.
//
// usage: php .github/scripts/merge-coverage.php <folder holding the .cov files>

use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Report\Thresholds;
use SebastianBergmann\CodeCoverage\Report\Text;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$folder = $argv[1] ?? '';
$files = glob($folder.'/*.cov') ?: [];
if ($files === []) {
    fwrite(STDERR, "No .cov file in '{$folder}': a shard wrote no coverage.\n");
    exit(1);
}

$merged = null;
foreach ($files as $file) {
    /** @var CodeCoverage $coverage */
    $coverage = require $file;
    if ($merged === null) {
        $merged = $coverage;
    } else {
        $merged->merge($coverage);
    }
}

echo (new Text(Thresholds::default()))->process($merged->getReport());
