<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Shell;
use PHPUnit\Framework\TestCase;
use React\ChildProcess\Process;
use React\Promise\Deferred;

use function React\Async\await;

/**
 * Temporary, for the CI comparison: how often a program is still running when its pipes were seen to close.
 */
final class ZzzProbeTest extends TestCase
{
    public function testMeasuresHowLongAfterItsPipesClosedAProgramIsSeenToEnd(): void
    {
        $late = 0;
        $runs = 300;

        for ($i = 0; $i < $runs; $i++) {
            $process = new Process(Shell::command([dirname(__DIR__) . '/Fixtures/fake-ffmpeg', '-i', 'pipe:0', 'x']));
            $process->start();
            $closed = 0;
            $over = new Deferred();

            foreach ([$process->stdout, $process->stderr] as $stream) {
                $stream->on('close', function () use (&$closed): void {
                    $closed = hrtime(true);
                });
            }

            $process->on('exit', function () use ($over): void {
                $over->resolve(hrtime(true));
            });
            $process->stdin->end('A sentence.');
            $late += (await($over->promise()) - $closed) > 20_000_000 ? 1 : 0;
        }

        fwrite(STDERR, "\nPROBE late={$late}/{$runs} php=" . PHP_VERSION . ' kernel=' . php_uname('r') . ' cpu=' . trim((string) shell_exec('grep -m1 "model name" /proc/cpuinfo; nproc; cat /sys/class/dmi/id/sys_vendor')) . "\n");
        $this->assertGreaterThan(0, $runs);
    }
}
