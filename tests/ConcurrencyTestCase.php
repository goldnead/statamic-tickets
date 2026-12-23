<?php

namespace Goldnead\Tickets\Tests;

use Closure;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use RuntimeException;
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
        // Skipped before there was anything to clean up.
        if (! $this->app) {
            return;
        }

        // The next test may be one that expects empty tables.
        $this->truncateTablesForAllConnections();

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
        // Everybody reads from the gate and is stuck there until the last
        // writing end is closed. A clock would do on an idle machine only.
        [$gate, $keeper] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0) ?: throw new RuntimeException('No socket pair.');
        $children = [];

        for ($i = 0; $i < $processes; $i++) {
            $pid = pcntl_fork();

            if ($pid === 0) {
                fclose($keeper);

                try {
                    DB::reconnect();
                    DB::select('select 1');
                    touch("{$folder}/ready-{$i}");
                    fread($gate, 1);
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

        // One file each: "ready", or the answer of somebody who could not connect.
        for ($wait = 0; $wait < 3000 && count(glob("{$folder}/*") ?: []) < $processes; $wait++) {
            usleep(10_000);
        }

        $ready = count(glob("{$folder}/ready-*") ?: []);
        fclose($keeper);

        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $this->assertSame($processes, $ready, 'Not everybody was at the start.');

        DB::reconnect();
        $answers = array_map(fn (int $i) => (string) file_get_contents("{$folder}/{$i}"), range(0, $processes - 1));
        array_map(unlink(...), glob("{$folder}/*") ?: []);
        rmdir($folder);

        return $answers;
    }
}
