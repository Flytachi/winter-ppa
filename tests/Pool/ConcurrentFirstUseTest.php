<?php

declare(strict_types=1);

namespace Flytachi\Winter\Ppa\Tests\Pool;

use Flytachi\Winter\Cdo\Config\SqliteDbConfig;
use Flytachi\Winter\Ppa\Pool\PpaConnectionPool;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;

/** A file-backed SQLite database for the coroutine pool. */
final class ConcurrentSqliteDb extends SqliteDbConfig
{
    public static string $file = '';

    public function setUp(): void
    {
        $this->path = self::$file;
    }
}

/**
 * A logger that yields on every record, as a file logger does under Swoole's hooks: the
 * write goes to an AIO thread and the coroutine waits for it.
 */
final class YieldingLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $lines = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->lines[] = (string) $message;
        if (\Swoole\Coroutine::getCid() > 0) {
            \Swoole\Coroutine::sleep(0.005);
        }
    }
}

/**
 * The first queries of a worker arrive together. Each found no pool, and while it waited
 * on its log record the others found none either: every one built a pool of its own, only
 * the last stayed registered, and the rest lived on unreachable — each with its connections
 * and its housekeeping timer. shutdown() could not reach them, the timers held the reactor,
 * and the worker was killed at max_wait_time ("worker exit timeout").
 */
final class ConcurrentFirstUseTest extends TestCase
{
    private YieldingLogger $log;

    protected function setUp(): void
    {
        if (!extension_loaded('swoole')) {
            self::markTestSkipped('the coroutine path needs Swoole.');
        }
        ConcurrentSqliteDb::$file = tempnam(sys_get_temp_dir(), 'ppa-concurrent-');
        $this->log = new YieldingLogger();
        PpaConnectionPool::setLogger($this->log);
    }

    protected function tearDown(): void
    {
        PpaConnectionPool::reset();
        @unlink(ConcurrentSqliteDb::$file);
    }

    /** @return list<string> */
    private function created(): array
    {
        return array_values(array_filter(
            $this->log->lines,
            static fn(string $line): bool => str_starts_with($line, 'pool created:'),
        ));
    }

    public function test_concurrent_first_queries_share_one_pool(): void
    {
        $timersLeft = null;
        \Swoole\Coroutine\run(function () use (&$timersLeft): void {
            $done = new \Swoole\Coroutine\WaitGroup();
            for ($i = 0; $i < 10; $i++) {
                $done->add();
                \Swoole\Coroutine::create(static function () use ($done): void {
                    \Swoole\Coroutine::defer(static fn() => $done->done());
                    PpaConnectionPool::db(ConcurrentSqliteDb::class)->query('SELECT 1');
                });
            }
            $done->wait();

            PpaConnectionPool::shutdown();
            $timersLeft = count(iterator_to_array(\Swoole\Timer::list()));
            // A leaked timer would keep this run() from ever returning: clear what is
            // left, so the test fails on the assertion instead of hanging.
            \Swoole\Timer::clearAll();
        });

        self::assertCount(1, $this->created(), 'one config, one pool');
        self::assertSame(0, $timersLeft, 'shutdown() reaches every housekeeping timer');
    }

    public function test_concurrent_first_use_registers_the_config_once(): void
    {
        \Swoole\Coroutine\run(function (): void {
            $done = new \Swoole\Coroutine\WaitGroup();
            for ($i = 0; $i < 10; $i++) {
                $done->add();
                \Swoole\Coroutine::create(static function () use ($done): void {
                    \Swoole\Coroutine::defer(static fn() => $done->done());
                    PpaConnectionPool::getConfigDb(ConcurrentSqliteDb::class);
                });
            }
            $done->wait();
            PpaConnectionPool::shutdown();
            \Swoole\Timer::clearAll();
        });

        $registered = array_filter(
            $this->log->lines,
            static fn(string $line): bool => str_starts_with($line, 'config registered:'),
        );
        self::assertCount(1, $registered);
    }
}
