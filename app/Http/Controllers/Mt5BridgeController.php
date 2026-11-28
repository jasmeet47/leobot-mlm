<?php

namespace App\Http\Controllers;

use App\Services\Mt5LiveService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class Mt5BridgeController extends Controller
{
    private function locked(Request $request): object
    {
        $account = DB::table('mt5_accounts')->where('id', $request->attributes->get('mt5_account_id'))->lockForUpdate()->first();
        abort_unless($account && $account->connector_id === $request->attributes->get('mt5_connector_id'), 401);

        return $account;
    }

    private function requested(object $account): bool
    {
        return (bool) $account->desired_connected || ($account->test_status === 'pending' && $account->test_requested_at && CarbonImmutable::parse($account->test_requested_at)->gt(now()->subMinutes(2)));
    }

    public function control(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request): JsonResponse {
            $account = $this->locked($request);
            DB::table('mt5_accounts')->where('id', $account->id)->update(['last_seen_at' => now()]);
            $active = $this->requested($account);
            $data = ['requested' => $active, 'revision' => $account->revision, 'refresh_seconds' => $account->refresh_seconds, 'last_sequence' => $account->last_sequence];
            if ($active) {
                $data += ['login' => Crypt::decryptString($account->login_encrypted), 'investor_password' => Crypt::decryptString($account->password_encrypted), 'broker_server' => $account->broker_server];
            }

            return response()->json($data);
        });
    }

    public function failure(Request $request): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|in:terminal_offline,login_failed,unsafe_account,data_unavailable']);
        DB::transaction(function () use ($request, $data): void {
            $account = $this->locked($request);
            $values = ['last_seen_at' => now(), 'last_error' => $data['reason'], 'test_status' => 'failed', 'test_requested_at' => null];
            if ($data['reason'] === 'unsafe_account') {
                $values += ['desired_connected' => false, 'read_only_verified_at' => null];
                DB::table('mt5_snapshots')->where('account_id', $account->id)->delete();
            }
            DB::table('mt5_accounts')->where('id', $account->id)->update($values);
        });

        return response()->json(['accepted' => true]);
    }

    public function snapshot(Request $request): JsonResponse
    {
        $decimal = ['required', 'string', 'regex:/\A-?\d{1,14}(?:\.\d{1,10})?\z/D'];
        $rules = ['sequence' => 'required|integer|min:1|max:9007199254740991', 'revision' => 'required|integer|min:1', 'read_only' => 'required|accepted', 'trade_allowed' => 'required|declined', 'login_digest' => 'required|string|size:64', 'server_digest' => 'required|string|size:64', 'captured_at' => 'required|date_format:Y-m-d\TH:i:s\Z', 'currency' => 'required|string|regex:/\A[A-Z]{3,8}\z/', 'positions' => 'present|array|max:500', 'history' => 'present|array|max:1000'];
        foreach (array_diff(Mt5LiveService::FIELDS, ['positions', 'history']) as $field) {
            $rules[$field] = $field === 'margin_level' ? ['present', 'nullable', 'string', $decimal[2]] : $decimal;
        }
        $rules['positions.*'] = 'array:ticket,symbol,direction,lot_size,open_price,current_price,stop_loss,take_profit,profit';
        $rules['history.*'] = 'array:ticket,symbol,direction,lot_size,price,closed_at,profit';
        foreach (['positions', 'history'] as $list) {
            $rules[$list.'.*.ticket'] = 'required|string|regex:/\A[0-9]{1,30}\z/';
            $rules[$list.'.*.symbol'] = 'required|string|max:40';
            $rules[$list.'.*.direction'] = 'required|in:buy,sell';
            foreach ($list === 'positions' ? ['lot_size', 'open_price', 'current_price', 'stop_loss', 'take_profit', 'profit'] : ['lot_size', 'price', 'profit'] as $field) {
                $rules[$list.'.*.'.$field] = $decimal;
            }
        }
        $rules['history.*.closed_at'] = 'required|date_format:Y-m-d\TH:i:s\Z';
        $data = $request->validate($rules);
        abort_unless($request->input('read_only') === true && $request->input('trade_allowed') === false, 422);
        abort_unless(CarbonImmutable::parse($data['captured_at'])->timestamp >= now()->timestamp - 60 && CarbonImmutable::parse($data['captured_at'])->timestamp <= now()->timestamp + 5, 422, 'Snapshot is not fresh.');

        return DB::transaction(function () use ($request, $data): JsonResponse {
            $account = $this->locked($request);
            abort_unless($this->requested($account) && (int) $data['revision'] === $account->revision, 409);
            abort_unless(hash_equals(hash('sha256', Crypt::decryptString($account->login_encrypted)), $data['login_digest']) && hash_equals(hash('sha256', $account->broker_server), $data['server_digest']), 422, 'Account identity mismatch.');
            abort_unless($data['sequence'] > $account->last_sequence, 409, 'Snapshot sequence already used.');
            // Reconstruct an allowlist; no account numbers, passwords, comments or arbitrary terminal data are stored.
            $payload = array_intersect_key($data, array_flip(array_merge(Mt5LiveService::FIELDS, ['currency'])));
            DB::table('mt5_snapshots')->updateOrInsert(['account_id' => $account->id], ['payload' => json_encode($payload), 'captured_at' => CarbonImmutable::parse($data['captured_at'])->utc(), 'received_at' => now()]);
            DB::table('mt5_accounts')->where('id', $account->id)->update(['last_sequence' => $data['sequence'], 'last_seen_at' => now(), 'last_synced_at' => CarbonImmutable::parse($data['captured_at'])->utc(), 'read_only_verified_at' => now(), 'test_status' => 'passed', 'test_requested_at' => null, 'last_error' => null]);

            return response()->json(['accepted' => true]);
        });
    }
}
