<?php

use App\Services\CopyTradingExecutionService;
use App\Support\DisposableDatabase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DisposableDatabase::assertSafe();
config(['copy_trading.sandbox_enabled' => true]);
if (isset($argv[2])) {
    DB::select("SELECT set_config('application_name', ?, false)", [$argv[2]]);
}
echo "ready\n";
flush();
try {
    $status = CopyTradingExecutionService::process((int) $argv[1]);
    echo json_encode(['ok' => true, 'status' => $status])."\n";
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => get_class($e)])."\n";
}
