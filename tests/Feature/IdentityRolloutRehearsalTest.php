<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\DisposableDatabase;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;
use Tests\Support\FinancialSeedState;
use Tests\TestCase;

final class IdentityRolloutRehearsalTest extends TestCase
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

    private function worker(string $action, ?int $id = null): Process
    {
        $args = [PHP_BINARY, base_path('tests/Support/identity-rehearsal-worker.php'), $action];
        if ($id !== null) {
            $args[] = (string) $id;
        }
        $p = new Process($args, base_path(), timeout: 30);
        $p->start();

        return $p;
    }

    private function ready(array $workers): void
    {
        $deadline = microtime(true) + 10;
        do {
            $count = count(array_filter($workers, fn ($p) => str_contains($p->getOutput(), "ready\n")));
            if ($count === count($workers)) {
                break;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        $this->assertSame(count($workers), $count, 'Independent workers must reach the synchronization barrier.');
    }

    private function workerResult(Process $p): array
    {
        $p->wait();
        $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());
        $lines = explode("\n", trim($p->getOutput()));

        return json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
    }

    private function snapshot(): string
    {
        $data = [];
        foreach (Schema::getTableListing() as $table) {
            if (! str_starts_with(basename(str_replace('.', '/', $table)), 'identity_')) {
                $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row))->all();
                sort($rows);
                $data[$table] = $rows;
            }
        }
        ksort($data);

        return hash('sha256', json_encode($data));
    }

    private function finishWorkers(array $workers): void
    {
        foreach ($workers as $p) {
            if ($p->isRunning()) {
                $p->stop();
            }
        }
    }

    private function record(string $name, array $data): void
    {
        $directory = getenv('IDENTITY_REHEARSAL_REPORT_DIR');
        if ($directory) {
            if (! is_dir($directory)) {
                mkdir($directory, 0700, true);
            }
            file_put_contents($directory.'/'.$name.'.json', json_encode($data, JSON_PRETTY_PRINT)."\n");
        }
    }

    public function test_eight_concurrent_pending_mappings_commit_one_identity_without_legacy_changes(): void
    {
        $u = User::factory()->create(['email' => 'identity-race@example.test']);
        $before = $this->snapshot();
        $workers = [];
        DB::beginTransaction();
        DB::statement('LOCK TABLE identity_members IN SHARE ROW EXCLUSIVE MODE');
        try {
            for ($i = 0; $i < 8; $i++) {
                $workers[] = $this->worker('map', $u->id);
            }
            $this->ready($workers);
            DB::commit();
            $results = array_map($this->workerResult(...), $workers);
            $this->assertCount(1, array_filter($results, fn ($r) => $r['ok']));
            $this->assertCount(7, array_filter($results, fn ($r) => ! $r['ok'] && $r['code'] === '23505'));
            $this->assertDatabaseCount('identity_members', 1);
            $this->assertDatabaseHas('identity_members', ['user_id' => $u->id, 'identity_status' => 'pending']);
            $this->assertSame($before, $this->snapshot());
            $this->record('mapping-race', ['workers' => 8, 'inserted' => 1, 'duplicates_rejected' => 7, 'legacy_unchanged' => true]);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $this->finishWorkers($workers);
        }
    }

    public function test_contended_rollback_aborts_while_eighty_legacy_login_requests_stay_available(): void
    {
        $before = $this->snapshot();
        $workers = [];
        DB::beginTransaction();
        DB::statement('LOCK TABLE identity_members IN ACCESS EXCLUSIVE MODE');
        try {
            $rollback = $this->worker('rollback');
            $workers[] = $rollback;
            for ($i = 0; $i < 8; $i++) {
                $workers[] = $this->worker('login');
            }
            $this->ready($workers);
            $r = $this->workerResult($rollback);
            $this->assertFalse($r['ok']);
            $this->assertSame('55P03', $r['code']);
            $this->assertLessThan(8000, $r['duration_ms']);
            $requests = 0;
            $latencies = [];
            foreach (array_slice($workers, 1) as $p) {
                $result = $this->workerResult($p);
                $this->assertTrue($result['ok'], json_encode($result));
                $this->assertSame([200], $result['statuses']);
                $requests += $result['requests'];
                $latencies = array_merge($latencies, $result['latencies_ms']);
            }
            $this->assertSame(80, $requests);
            DB::commit();
            $this->assertTrue(Schema::hasTable('identity_members'));
            $this->assertSame($before, $this->snapshot());
            sort($latencies);
            $this->record('locked-rollback-load', ['workers' => 8, 'requests' => $requests, 'statuses' => [200], 'errors' => 0, 'rollback_code' => $r['code'], 'rollback_duration_ms' => $r['duration_ms'], 'p95_ms' => $latencies[(int) ceil(count($latencies) * .95) - 1], 'max_ms' => max($latencies), 'legacy_unchanged' => true]);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $this->finishWorkers($workers);
        }
    }
}
