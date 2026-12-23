<?php

namespace Goldnead\Tickets\Tests;

use Closure;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Runs the same thing in many processes at the same moment, each with its own
 * connection to a real database server.
 */
abstract class ConcurrencyTestCase extends TestCase
{
    // Empties the tables before each test. Migrating again took seven seconds.
    use DatabaseTruncation;

    /** Nothing in a transaction: the other processes have to see the rows. */
    protected $connectionsToTransact = [];

    /** The default brand comes from a migration, not from a test. */
    protected $exceptTables = ['brands'];

    protected function setUp(): void
    {
        if (env('DB_DRIVER', 'sqlite') === 'sqlite') {
            $this->markTestSkipped('Needs MySQL or Postgres: vendor/bin/pest -c phpunit.mysql.xml');
        }

        parent::setUp();
    }

    protected function tearDown(): void
    {
        // The next test may be one that expects empty tables.
        if ($this->app) {
            $this->truncateTablesForAllConnections();
        }

        parent::tearDown();
    }

    /**
     * @param  Closure(int): string  $do  gets the number of the process
     * @return list<string> what each of them returned, or "ERROR …"
     */
    protected function atOnce(int $processes, Closure $do): array
    {
        $folder = sys_get_temp_dir().'/tickets-'.bin2hex(random_bytes(6));
        mkdir($folder);

        // A connection cannot be shared between processes.
        DB::disconnect();
        $start = microtime(true) + 0.4;
        $children = [];

        for ($i = 0; $i < $processes; $i++) {
            $pid = pcntl_fork();

            if ($pid === 0) {
                try {
                    DB::reconnect();
                    DB::select('select 1');
                    // Everybody is connected and waits for the same moment.
                    time_sleep_until(max($start, microtime(true) + 0.001));
                    $answer = $do($i);
                } catch (Throwable $e) {
                    $answer = 'ERROR '.$e::class.': '.$e->getMessage();
                }

                file_put_contents("{$folder}/{$i}", $answer);
                // Ends here, without the parent's shutdown functions.
                posix_kill(posix_getpid(), SIGKILL);
            }

            $children[] = $pid;
        }

        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }

        DB::reconnect();
        $answers = array_map(fn (int $i) => (string) file_get_contents("{$folder}/{$i}"), range(0, $processes - 1));
        array_map(unlink(...), glob("{$folder}/*") ?: []);
        rmdir($folder);

        return $answers;
    }
}
