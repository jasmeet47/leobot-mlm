<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\WalletService;
use App\Support\DisposableDatabase;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\FinancialSeedState;
use Tests\TestCase;

final class RestakingConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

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
    private function simultaneous(array $requests, bool $disable = false, string $lockTable = 'staking_controls', int $lockId = 1): array
    {
        $processes = [];
        DB::beginTransaction();
        DB::table($lockTable)->where('id', $lockId)->lockForUpdate()->first();
        try {
            foreach ($requests as $request) {
                [$id, $amount, $key] = $request;
                $process = new Process([PHP_BINARY, base_path('tests/Support/staking-worker.php'), (string) $id, $amount, $key, ...array_map('strval', array_slice($request, 3))], base_path(), timeout: 20);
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
                DB::table('restaking_controls')->where('id', 1)->update(['enabled' => false]);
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

    private function funded(): User
    {
        DB::table('staking_controls')->where('id', 1)->update(['enabled' => true]);
        DB::table('restaking_controls')->where('id', 1)->update(['enabled' => true]);
        $member = User::factory()->create(['role' => 'member', 'status' => 'active', 'available_balance' => '0']);
        WalletService::credit($member->id, 'available_balance', '100', 'generation_income_settlement', 'restake_concurrent_income_'.$member->id);

        return $member;
    }

    public function test_simultaneous_duplicate_restakes_have_one_wallet_debit(): void
    {
        $member = $this->funded();
        $r = [$member->id, '80', 'restake_concurrent_001', 'restaking'];
        $results = $this->simultaneous([$r, $r], false, 'restaking_controls');
        $this->assertTrue($results[0]['ok']);
        $this->assertSame($results[0], $results[1]);
        $this->assertSame('20.00000000', $member->fresh()->available_balance);
        $this->assertDatabaseCount('commission_restakes', 1);
        $this->assertDatabaseCount('staking_positions', 1);
    }

    public function test_different_concurrent_restakes_cannot_spend_the_same_income(): void
    {
        $member = $this->funded();
        $results = $this->simultaneous([[$member->id, '80', 'restake_concurrent_001', 'restaking'], [$member->id, '80', 'restake_concurrent_002', 'restaking']], false, 'restaking_controls');
        $this->assertCount(1, array_filter($results, fn ($r) => $r['ok']));
        $this->assertSame('20.00000000', $member->fresh()->available_balance);
        $this->assertDatabaseCount('commission_restakes', 1);
    }

    public function test_admin_off_switch_rejects_waiting_restakes(): void
    {
        $member = $this->funded();
        $results = $this->simultaneous([[$member->id, '20', 'restake_concurrent_001', 'restaking']], true, 'restaking_controls');
        $this->assertFalse($results[0]['ok']);
        $this->assertSame('100.00000000', $member->fresh()->available_balance);
        $this->assertDatabaseCount('commission_restakes', 0);
    }
}
