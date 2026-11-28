<?php

namespace App\Console\Commands;

use App\Services\Mt5LiveService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ProvisionMt5Bridge extends Command
{
    protected $signature = 'mt5:provision {account} {--owner-id=} {--output=} {--production-approved : Explicit owner approval for provisioning the identified Live database}';

    protected $description = 'Write a one-time MT5 bridge credential file outside the web application (explicit owner approval for Live)';

    public function handle(): int
    {
        $db = DB::connection();
        $liveDatabase = $db->getDriverName() === 'pgsql' && preg_match('/\Adpg-db061ugu01pc7390ooig(?:-[a-z0-9]+)?(?:\.[a-z0-9.-]+)?\z/D', (string) $db->getConfig('host')) === 1;
        $restrictedStage = ! app()->environment(['local', 'testing']) && config('app.release_stage') !== 'beta';
        if ($liveDatabase || $restrictedStage) {
            $service = getenv('RENDER_SERVICE_ID');
            if (! $this->option('production-approved') || ! $liveDatabase || ($service && $service !== 'srv-db05ocad0e5s73a77rb0')) {
                $this->error('Production provisioning requires explicit owner approval and the identified Live database/service.');

                return self::FAILURE;
            }
        }
        $owner = DB::table('users')->where('id', $this->option('owner-id'))->whereIn('role', ['admin', 'super_admin'])->where('status', 'active')->where('is_blocked', false)->whereNull('deleted_at')->first();
        $output = (string) $this->option('output');
        $directory = realpath(dirname($output));
        $origin = rtrim((string) config('app.url'), '/');
        $url = parse_url($origin);
        if (! $owner || ! $directory || ! str_starts_with($output, DIRECTORY_SEPARATOR) || str_starts_with($directory.DIRECTORY_SEPARATOR, realpath(base_path()).DIRECTORY_SEPARATOR) || ($url['scheme'] ?? '') !== 'https' || empty($url['host']) || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment']) || ! empty($url['path'])) {
            $this->error('Use an authorized owner ID, HTTPS APP_URL origin and an absolute output path outside the application.');

            return self::FAILURE;
        }
        $handle = @fopen($directory.DIRECTORY_SEPARATOR.basename($output), 'x');
        if (! $handle) {
            $this->error('Output must be a new private file. Existing files are never overwritten.');

            return self::FAILURE;
        }
        chmod($output, 0600);
        try {
            DB::transaction(function () use ($owner, $handle, $origin): void {
                $id = (int) $this->argument('account');
                $account = DB::table('mt5_accounts')->where('id', $id)->lockForUpdate()->first();
                if (! $account) {
                    throw new \RuntimeException('MT5 account not found.');
                }
                $key = (string) Str::uuid();
                $secret = bin2hex(random_bytes(32));
                DB::table('mt5_accounts')->where('id', $id)->update(['connector_id' => $key, 'connector_secret_encrypted' => Crypt::encryptString($secret), 'last_sequence' => 0, 'desired_connected' => false, 'last_synced_at' => null, 'read_only_verified_at' => null, 'test_status' => 'not_tested', 'test_requested_at' => null, 'updated_at' => now()]);
                DB::table('mt5_snapshots')->where('account_id', $id)->delete();
                $json = json_encode(['origin' => $origin, 'connector_id' => $key, 'secret' => $secret, 'terminal_path' => 'C:\\Program Files\\MetaTrader 5\\terminal64.exe'], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
                if (fwrite($handle, $json) !== strlen($json) || ! fflush($handle)) {
                    throw new \RuntimeException('Cannot write private provisioning file.');
                }
                Mt5LiveService::audit($owner->id, $id, 'connector_rotated');
            });
        } catch (\Throwable) {
            fclose($handle);
            unlink($output);
            $this->error('Provisioning failed. No connector credential was kept.');

            return self::FAILURE;
        }
        fclose($handle);
        $this->info('Private provisioning file created. Transfer it securely to the Windows owner; never paste it into chat or a web page.');

        return self::SUCCESS;
    }
}
