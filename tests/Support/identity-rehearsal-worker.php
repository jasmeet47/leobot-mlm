<?php

use App\Support\DisposableDatabase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DisposableDatabase::assertSafe();
config(['session.driver' => 'array', 'cache.default' => 'array', 'mail.default' => 'array', 'leobot_auth.captcha_enabled' => false]);
$action = $argv[1] ?? '';
echo "ready\n";
flush();
$start = microtime(true);
try {
    if ($action === 'map') {
        $user = DB::table('users')->where('id', (int) ($argv[2] ?? 0))->first();
        if (! $user || ! str_ends_with($user->email, '@example.test')) {
            throw new RuntimeException('Synthetic fixture required.');
        }
        DB::table('identity_members')->insert(['subject' => (string) Str::uuid(), 'user_id' => $user->id, 'public_member_id' => $user->username]);
        $result = ['ok' => true, 'inserted' => 1];
    } elseif ($action === 'rollback') {
        DB::transaction(function (): void {
            $migration = require database_path('migrations/2026_12_05_052853_create_unified_identity_expansion_tables.php');
            $migration->down();
        });
        $result = ['ok' => true];
    } elseif ($action === 'login') {
        $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
        $statuses = [];
        $latencies = [];
        for ($i = 0; $i < 10; $i++) {
            $requestStart = microtime(true);
            $request = Request::create('/login', 'GET');
            $response = $kernel->handle($request);
            $statuses[] = $response->getStatusCode();
            $kernel->terminate($request, $response);
            $latencies[] = round((microtime(true) - $requestStart) * 1000, 2);
        }
        $result = ['ok' => count(array_filter($statuses, fn ($status) => $status !== 200)) === 0, 'requests' => count($statuses), 'latencies_ms' => $latencies, 'statuses' => array_values(array_unique($statuses))];
    } else {
        throw new RuntimeException('Unsupported rehearsal operation.');
    }
} catch (Throwable $e) {
    $result = ['ok' => false, 'error' => get_class($e), 'code' => (string) $e->getCode()];
}
echo json_encode($result + ['duration_ms' => (int) ((microtime(true) - $start) * 1000)])."\n";
