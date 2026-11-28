<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Mt5BetaAccess;
use App\Services\Mt5LiveService as Mt5;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class Mt5LiveController extends Controller
{
    private function accounts(): Collection
    {
        // Explicit projection: credentials and connector keys never enter view data.
        $accounts = DB::table('mt5_accounts')->orderBy('id')->get(['id', 'display_name', 'broker_server', 'visibility', 'refresh_seconds', 'display_fields', 'desired_connected', 'last_synced_at', 'last_seen_at', 'last_error', 'read_only_verified_at', 'test_status', 'test_requested_at']);
        foreach ($accounts as $account) {
            $account->connection_status = Mt5::status($account);
            $account->can_connect = Mt5::canConnect($account);
            $account->test_status = $account->test_status === 'pending' && $account->test_requested_at && CarbonImmutable::parse($account->test_requested_at)->lt(now()->subMinutes(2)) ? 'timed_out' : $account->test_status;
            $account->fields = json_decode($account->display_fields, true);
        }

        return $accounts;
    }

    public function index(): View
    {
        $accounts = $this->accounts();
        $betaDownloadAllowed = app(Mt5BetaAccess::class)->allowed();
        $downloadKeys = [];
        if ($betaDownloadAllowed) {
            foreach ($accounts as $account) {
                $key = (string) Str::uuid();
                request()->session()->put('mt5_beta_download_'.$account->id, $key);
                $downloadKeys[$account->id] = $key;
            }
        }

        return view('admin.mt5-live', ['betaDownloadAllowed' => $betaDownloadAllowed, 'downloadKeys' => $downloadKeys, 'accounts' => $accounts, 'settings' => DB::table('mt5_display_settings')->where('id', 1)->first(), 'fields' => Mt5::allFields()]);
    }

    public function downloadBetaConnector(Request $request, int $id): StreamedResponse
    {
        abort_unless(app(Mt5BetaAccess::class)->allowed(), 404);
        $data = $request->validate(['replace_connector_confirmed' => 'accepted', 'download_key' => 'required|uuid']);
        abort_unless(DB::table('mt5_accounts')->where('id', $id)->exists(), 404);
        $expected = $request->session()->pull('mt5_beta_download_'.$id);
        abort_unless(is_string($expected) && hash_equals($expected, $data['download_key']), 409, 'Reload the MT5 page before downloading again.');
        $directory = sys_get_temp_dir().'/lumiflowon-mt5-'.bin2hex(random_bytes(16));
        abort_unless(mkdir($directory, 0700), 503);
        $file = $directory.'/connector.json';
        $cleanup = static function () use ($file, $directory): void {
            if (is_file($file)) {
                @unlink($file);
            }
            if (is_dir($directory)) {
                @rmdir($directory);
            }
        };
        register_shutdown_function($cleanup);
        try {
            $result = Artisan::call('mt5:provision', ['account' => $id, '--owner-id' => $request->user()->id, '--output' => $file]);
            abort_unless($result === 0 && is_file($file), 503, 'Private Beta provisioning failed. Reload before retrying.');
        } catch (\Throwable $error) {
            $cleanup();
            throw $error;
        }

        return response()->streamDownload(static function () use ($file, $cleanup): void {
            try {
                readfile($file);
            } finally {
                $cleanup();
            }
        }, 'LumiFlowOn-MT5-Beta-connector.json', ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'private, no-store, max-age=0', 'Pragma' => 'no-cache', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer', 'X-Frame-Options' => 'DENY']);
    }

    public function status(): JsonResponse
    {
        return response()->json(['accounts' => $this->accounts()->map(fn ($account) => ['id' => $account->id, 'status' => $account->connection_status, 'can_connect' => $account->can_connect, 'test_status' => $account->test_status, 'last_synced_at' => $account->last_synced_at, 'last_seen_at' => $account->last_seen_at])])->header('Cache-Control', 'no-store, private');
    }

    public function save(Request $request, ?int $id = null): RedirectResponse
    {
        $data = $request->validate(['display_name' => 'required|string|max:80', 'login_number' => [$id ? 'nullable' : 'required', 'string', 'regex:/\A[1-9][0-9]{0,19}\z/'], 'investor_password' => [$id ? 'nullable' : 'required', 'string', 'min:1', 'max:200'], 'broker_server' => 'required|string|max:100', 'visibility' => 'required|in:public,members,hidden', 'refresh_seconds' => ['required', Rule::in([5, 10, 15, 30, 60])], 'display_fields' => 'sometimes|array', 'display_fields.*' => ['string', Rule::in(Mt5::allFields())]]);
        DB::transaction(function () use ($id, $data, $request): void {
            $old = $id ? DB::table('mt5_accounts')->where('id', $id)->lockForUpdate()->first() : null;
            abort_if($id && ! $old, 404);
            $login = ! empty($data['login_number']) ? $data['login_number'] : Crypt::decryptString($old->login_encrypted);
            abort_if(str_contains($data['display_name'], $login), 422, 'Use a display name without the full MT5 login number.');
            $values = ['display_name' => $data['display_name'], 'broker_server' => $data['broker_server'], 'visibility' => $data['visibility'], 'refresh_seconds' => $data['refresh_seconds'], 'display_fields' => json_encode($data['display_fields'] ?? []), 'updated_at' => now()];
            foreach (['login_number' => 'login_encrypted', 'investor_password' => 'password_encrypted'] as $field => $column) {
                if (isset($data[$field])) {
                    $values[$column] = Crypt::encryptString($data[$field]);
                }
            }
            if (! $old || isset($values['login_encrypted']) || isset($values['password_encrypted']) || $old->broker_server !== $data['broker_server']) {
                $values += ['desired_connected' => false, 'revision' => $old ? $old->revision + 1 : 1, 'read_only_verified_at' => null, 'last_synced_at' => null, 'last_error' => null, 'test_status' => 'not_tested', 'test_requested_at' => null];
                if ($old) {
                    DB::table('mt5_snapshots')->where('account_id', $id)->delete();
                }
            }
            if ($old) {
                DB::table('mt5_accounts')->where('id', $id)->update($values);
            } else {
                $id = DB::table('mt5_accounts')->insertGetId($values + ['created_at' => now()]);
            }
            Mt5::audit($request->user()->id, $id, $old ? 'settings_updated' : 'account_created');
        });

        return back()->with('status', 'MT5 settings saved. Changed credentials require a new read-only connection test.');
    }

    public function control(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate(['action' => 'required|in:test,connect,disconnect']);
        DB::transaction(function () use ($id, $data, $request): void {
            $account = DB::table('mt5_accounts')->where('id', $id)->lockForUpdate()->first();
            abort_unless($account, 404);
            $values = ['updated_at' => now()];
            if ($data['action'] === 'test') {
                if (! $account->connector_id) {
                    throw ValidationException::withMessages(['mt5' => 'Provision the Windows bridge first. On Beta, download the private connector JSON from this account card and select it in the Windows installer.'])->redirectTo(route('admin.mt5-live'));
                }
                $values += ['test_requested_at' => now(), 'test_status' => 'pending'];
            } elseif ($data['action'] === 'connect') {
                if (! Mt5::canConnect($account)) {
                    throw ValidationException::withMessages(['mt5' => 'No verified MT5 connection yet. Keep the Windows bridge running with the current private connector JSON, click Test Connection, wait for Test PASS and a recent successful sync, then click Connect. No connection was enabled.'])->redirectTo(route('admin.mt5-live'));
                }
                $values['desired_connected'] = true;
            } else {
                $values += ['desired_connected' => false, 'test_requested_at' => null, 'test_status' => 'not_tested'];
            }
            DB::table('mt5_accounts')->where('id', $id)->update($values);
            Mt5::audit($request->user()->id, $id, $data['action']);
        });

        return redirect()->route('admin.mt5-live')->with('status', match ($data['action']) {
            'test' => 'Test requested. Keep the Windows bridge running; wait up to two minutes for Test PASS and a recent successful sync. Requesting a test does not mean the connection passed.',
            'connect' => 'MT5 connection enabled after a recent read-only test. Only fresh snapshots are shown as connected.',
            'disconnect' => 'MT5 connector disconnected. No trading positions were modified.',
        });
    }

    public function select(Request $request): RedirectResponse
    {
        $data = $request->validate(['enabled' => 'required|boolean', 'selected_account_id' => 'nullable|integer|exists:mt5_accounts,id']);
        DB::transaction(function () use ($data, $request): void {
            DB::table('mt5_display_settings')->where('id', 1)->lockForUpdate()->first();
            DB::table('mt5_display_settings')->where('id', 1)->update(['enabled' => $request->boolean('enabled'), 'selected_account_id' => $data['selected_account_id'] ?? null, 'updated_at' => now()]);
            Mt5::audit($request->user()->id, $data['selected_account_id'] ?? null, $request->boolean('enabled') ? 'display_enabled' : 'display_disabled');
        });

        return back()->with('status', 'MT5 website display saved.');
    }
}
