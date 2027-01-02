<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Names the test classes holding the most memory, once, when a run has used
 * most of its limit. PHPUnit keeps every test's object until the
 * run ends, so what a test leaves in a property is held by every test after
 * it, and the test that dies for it is some other one. PHPUnit also buffers
 * what a test prints, the fatal error that ends the run included, so that is
 * said here too.
 */
final class KeptMemory implements Extension
{
    private const NAMED = 10;
    /** The share of the limit a run is told of; one in 2026-12 used 0.78. */
    private const NEAR = 0.85;

    /** @var array<string, int> bytes left behind, by test class */
    private array $kept = [];
    private int $last = 0;
    private bool $said = false;
    private ?string $running = null;
    private readonly int $limit;
    /** @var resource */
    private $out;

    /** @param resource|null $out */
    public function __construct(?int $limit = null, $out = null)
    {
        $this->limit = $limit ?? self::bytes((string) ini_get('memory_limit'));
        $this->out = $out ?? STDERR;
        // A child a test forks has the parent's process id here, not its own.
        $pid = getmypid();
        register_shutdown_function(function () use ($pid): void {
            if (getmypid() === $pid) {
                $this->ended(error_get_last());
            }
        });
    }

    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscribers(
            new class ($this) implements PreparationStartedSubscriber {
                public function __construct(private readonly KeptMemory $memory)
                {
                }

                public function notify(PreparationStarted $event): void
                {
                    $this->memory->started($event->test()->id());
                }
            },
            new class ($this) implements FinishedSubscriber {
                public function __construct(private readonly KeptMemory $memory)
                {
                }

                public function notify(Finished $event): void
                {
                    $this->memory->finished($event->test()->id());
                }
            }
        );
    }

    public function started(string $test): void
    {
        $this->running = $test;
    }

    /** @param array{type: int, message: string, file: string, line: int}|null $error the last error PHP recorded */
    public function ended(?array $error): void
    {
        if ($this->running === null || $error === null || ($error['type'] & (E_ERROR | E_CORE_ERROR | E_COMPILE_ERROR)) === 0) {
            return;
        }
        fwrite($this->out, "\nThe run died in $this->running:\n  {$error['message']}\n  {$error['file']}:{$error['line']}\n");
    }

    public function finished(string $test): void
    {
        $this->running = null;
        $this->after($test, memory_get_usage(), memory_get_usage(true));
    }

    /** @param int $reserved what the limit is compared with: the used memory and the gaps in it */
    public function after(string $test, int $used, int $reserved): void
    {
        $class = explode('::', $test, 2)[0];
        $this->kept[$class] = ($this->kept[$class] ?? 0) + $used - $this->last;
        $this->last = $used;
        if ($this->said || $this->limit <= 0 || $reserved < $this->limit * self::NEAR) {
            return;
        }
        $this->said = true;
        arsort($this->kept);
        $lines = [];
        foreach (array_slice($this->kept, 0, self::NAMED, true) as $name => $bytes) {
            $lines[] = sprintf('  %6.1f MB  %s', $bytes / 1048576, $name);
        }
        fwrite($this->out, sprintf(
            "\nThis run holds %d MB of its %d MB memory limit. Held since these classes ran (the first one also counts every test case and data set, loaded before it):\n%s\n",
            intdiv($reserved, 1048576),
            intdiv($this->limit, 1048576),
            implode("\n", $lines)
        ));
    }

    /** memory_limit in bytes; 0 for none. */
    public static function bytes(string $limit): int
    {
        $limit = trim($limit);
        if (preg_match('/^(\d+)([KMG]?)$/i', $limit, $m) !== 1) {
            return 0;
        }

        return (int) $m[1] * ['' => 1, 'K' => 1024, 'M' => 1048576, 'G' => 1073741824][strtoupper($m[2])];
    }
}
