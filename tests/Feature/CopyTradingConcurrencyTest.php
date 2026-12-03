<?php

namespace Tests\Feature;

use App\Services\CopyTradingExecutionService;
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
    private function simultaneous(array $requests, bool $disable = false, string $lockTable = 'copy_trading_settings', int $lockId = 1): array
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
}
