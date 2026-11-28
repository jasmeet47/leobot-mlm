<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class Mt5BetaAccess
{
    public static function matches(string $service, string $stage, string $origin, string $driver, string $host): bool
    {
        return $service === 'srv-dbfhk8avcj2c7386lg5g' && $stage === 'beta'
            && rtrim($origin, '/') === 'https://lumiflowon-beta.onrender.com' && $driver === 'pgsql'
            && preg_match('/\Adpg-dbfg8n7avr4c73e23vog(?:-[a-z0-9]+)?(?:\.[a-z0-9.-]+)?\z/D', $host) === 1;
    }

    public function allowed(): bool
    {
        $db = DB::connection();

        return self::matches((string) getenv('RENDER_SERVICE_ID'), (string) config('app.release_stage'), (string) config('app.url'), $db->getDriverName(), (string) $db->getConfig('host'));
    }
}
