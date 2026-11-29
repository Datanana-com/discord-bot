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

    public function testMeasuresWhyTheFirstOfThreeProgramsIsSeenToEndAfterTheLast(): void
    {
        $inverted = $polled = 0;
        $rounds = 300;

        for ($i = 0; $i < $rounds; $i++) {
            $closed = $ended = [];
            $over = new Deferred();
            $processes = [];

            foreach ([0, 1, 2] as $n) {
                $processes[$n] = $process = new Process(Shell::command([dirname(__DIR__) . '/Fixtures/fake-ffmpeg', '-i', 'pipe:0', 'x']));
                $process->start();

                foreach ([$process->stdout, $process->stderr] as $stream) {
                    $stream->on('close', function () use (&$closed, $n): void {
                        $closed[$n] = hrtime(true);
                    });
                }

                $process->on('exit', function () use (&$ended, $n, $over): void {
                    $ended[$n] = hrtime(true);
                    count($ended) === 3 && $over->resolve(null);
                });
            }

            foreach ($processes as $process) {
                $process->stdin->end('A sentence.');
            }

            await($over->promise());

            if ($ended[0] > $ended[2]) {
                $inverted++;
                $polled += $ended[0] - $closed[0] > 20_000_000 ? 1 : 0;
            }
        }

        fwrite(STDERR, "
PROBE3 inverted={$inverted}/{$rounds} of which noticed by the 0.1 s poll={$polled}
");
        $this->assertGreaterThan(0, $rounds);
    }
}
