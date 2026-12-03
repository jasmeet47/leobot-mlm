<?php

namespace Tests\Feature;

use App\Services\CopyTradingExecutionService;
use App\Services\CopyTradingService;
use App\Support\DisposableDatabase;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\FinancialSeedState;
use Tests\TestCase;

final class CopyTradingConcurrencyTest extends TestCase
{
    use DatabaseTruncation, \Tests\Support\CopyTradingFixtures;

    protected function beforeTruncatingDatabase(): void
    {
        DisposableDatabase::assertSafe();
        FinancialSeedState::captureIfNeeded();
    }

    protected function afterTruncatingDatabase(): void
    {
        FinancialSeedState::restoreOrCapture();
    }

    /** @return list<array{ok: bool, id?: int, error?: string}> */
    private function simultaneous(array $requests, bool $disable = false, string $lockTable = 'copy_trading_settings', int $lockId = 1, bool $stop = false): array
    {
        $processes = [];
        DB::beginTransaction();
        DB::table($lockTable)->where('id', $lockId)->lockForUpdate()->first();
        try {
            foreach ($requests as $request) {
                $id = $request;
                $process = new Process([PHP_BINARY, base_path('tests/Support/copy-trading-worker.php'), (string) $id], base_path(), timeout: 20);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 10;
            do {
                $ready = count(array_filter($processes, fn ($p) => str_contains($p->getOutput(), "ready\n")));
                if ($ready === count($requests)) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            $this->assertSame(count($requests), $ready, 'Every independent worker must reach the locked operation');
            if ($disable) {
                DB::table('copy_trading_settings')->where('id', 1)->update(['enabled' => false]);
            }
            if ($stop) {
                CopyTradingService::control($this->copyMember, $this->subId, 'stopped');
            }
            DB::commit();
            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $lines = explode("\n", trim($process->getOutput()));
                $results[] = json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
            }

            return $results;
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
        }
    }

    private function signalId(): int
    {
        return CopyTradingExecutionService::signal($this->copyAdmin, $this->masterId, 'race-open', ['action' => 'open', 'position_key' => 'race-position', 'symbol' => 'EURUSD', 'direction' => 'buy', 'master_lot' => '1'])[0];
    }

    public function test_two_workers_process_one_operation_exactly_once(): void
    {
        $this->sandbox();
        $id = $this->signalId();
        $r = $this->simultaneous([$id, $id]);
        $this->assertTrue($r[0]['ok']);
        $this->assertTrue($r[1]['ok']);
        $this->assertDatabaseCount('copy_sandbox_orders', 1);
        $this->assertDatabaseCount('copy_positions', 1);
    }

    public function test_global_off_commits_before_waiting_workers_and_blocks_all_new_orders(): void
    {
        $this->sandbox();
        $id = $this->signalId();
        $r = $this->simultaneous([$id, $id], true);
        $this->assertTrue($r[0]['ok']);
        $this->assertTrue($r[1]['ok']);
        $this->assertDatabaseCount('copy_sandbox_orders', 0);
        $this->assertDatabaseHas('copy_operations', ['id' => $id, 'status' => 'blocked']);
    }

    public function test_member_stop_commits_before_waiting_workers_and_cancels_all_entries(): void
    {
        $this->sandbox();
        $id = $this->signalId();
        $r = $this->simultaneous([$id, $id], stop: true);
        $this->assertTrue($r[0]['ok']);
        $this->assertTrue($r[1]['ok']);
        $this->assertDatabaseCount('copy_sandbox_orders', 0);
        $this->assertDatabaseHas('copy_subscriptions', ['id' => $this->subId, 'status' => 'stopped']);
    }

    public function test_worker_killed_after_sandbox_insert_rolls_back_and_recovery_is_exactly_once(): void
    {
        $this->sandbox();
        $id = $this->signalId();
        $tag = 'copy-v11-crash-'.bin2hex(random_bytes(6));
        $worker = new Process([PHP_BINARY, base_path('tests/Support/copy-trading-worker.php'), (string) $id, $tag], base_path(), timeout: 20);
        $backend = null;
        DB::unprepared('CREATE FUNCTION public.copy_v11_crash_delay() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN PERFORM pg_sleep(10); RETURN NEW; END; $$; CREATE TRIGGER copy_v11_crash_delay BEFORE INSERT ON copy_positions FOR EACH ROW EXECUTE FUNCTION public.copy_v11_crash_delay();');
        try {
            $worker->start();
            $deadline = microtime(true) + 8;
            do {
                $backend = DB::table('pg_stat_activity')->where('application_name', $tag)->where('wait_event', 'PgSleep')->first(['pid']);
                if ($backend) {
                    break;
                }usleep(20000);
            } while (microtime(true) < $deadline);
            $this->assertNotNull($backend, 'Worker must reach the pre-commit position-insert trigger after sandbox order creation');
            $worker->stop(0, 9);
            DB::select('SELECT pg_terminate_backend(?)', [(int) $backend->pid]);
            $backend = null;
            $this->assertDatabaseCount('copy_sandbox_orders', 0);
            $this->assertDatabaseCount('copy_positions', 0);
            $this->assertDatabaseHas('copy_operations', ['id' => $id, 'status' => 'queued', 'attempts' => 0]);
        } finally {
            if ($worker->isRunning()) {
                $worker->stop(0, 9);
            }
            if ($backend) {
                DB::select('SELECT pg_terminate_backend(?)', [(int) $backend->pid]);
            }
            DB::unprepared('DROP TRIGGER IF EXISTS copy_v11_crash_delay ON copy_positions; DROP FUNCTION IF EXISTS public.copy_v11_crash_delay();');
        }
        $r = $this->simultaneous([$id, $id]);
        $this->assertTrue($r[0]['ok']);
        $this->assertTrue($r[1]['ok']);
        $this->assertDatabaseCount('copy_sandbox_orders', 1);
        $this->assertDatabaseCount('copy_positions', 1);
    }
}
