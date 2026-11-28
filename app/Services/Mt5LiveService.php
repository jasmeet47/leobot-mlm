<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class Mt5LiveService
{
    public const FIELDS = ['balance', 'equity', 'floating_profit', 'used_margin', 'free_margin', 'margin_level', 'positions', 'history', 'daily_profit', 'weekly_profit', 'monthly_profit'];

    public const POSITION_COLUMNS = ['ticket', 'symbol', 'direction', 'lot_size', 'open_price', 'current_price', 'stop_loss', 'take_profit', 'profit'];

    public const HISTORY_COLUMNS = ['ticket', 'symbol', 'direction', 'lot_size', 'price', 'closed_at', 'profit'];

    public static function allFields(): array
    {
        return array_merge(self::FIELDS, array_map(fn ($key) => 'positions_'.$key, self::POSITION_COLUMNS), array_map(fn ($key) => 'history_'.$key, self::HISTORY_COLUMNS));
    }

    public static function audit(?int $actor, ?int $account, string $action): void
    {
        DB::table('mt5_admin_audits')->insert(['actor_id' => $actor, 'account_id' => $account, 'action' => $action, 'created_at' => now()]);
    }

    public static function canConnect(object $account): bool
    {
        return $account->read_only_verified_at !== null && $account->test_status === 'passed' && $account->last_error === null
            && CarbonImmutable::parse($account->read_only_verified_at)->gt(now()->subMinutes(5));
    }

    public static function status(object $account): string
    {
        if (! $account->desired_connected || $account->last_error !== null || $account->read_only_verified_at === null) {
            return 'disconnected';
        }
        if ($account->last_synced_at === null || CarbonImmutable::parse($account->last_synced_at)->lt(now()->subSeconds(max(15, 3 * $account->refresh_seconds)))) {
            return 'stale';
        }

        return 'connected';
    }

    public static function display(Request $request): array
    {
        $settings = DB::table('mt5_display_settings')->where('id', 1)->first();
        abort_unless($settings && $settings->enabled && $settings->selected_account_id, 404);
        $account = DB::table('mt5_accounts')->where('id', $settings->selected_account_id)->first();
        abort_unless($account && $account->visibility !== 'hidden', 404);
        if ($account->visibility === 'members') {
            $user = $request->user();
            abort_unless($user && $user->deleted_at === null && ! $user->is_blocked && $user->status === 'active' && in_array($user->role, ['member', 'admin', 'super_admin'], true), 403);
        }
        $snapshot = DB::table('mt5_snapshots')->where('account_id', $account->id)->first();
        $payload = $snapshot ? json_decode($snapshot->payload, true, 512, JSON_THROW_ON_ERROR) : [];
        $fields = json_decode($account->display_fields, true, 512, JSON_THROW_ON_ERROR);
        $data = [];
        foreach (self::FIELDS as $field) {
            if (in_array($field, $fields, true) && array_key_exists($field, $payload)) {
                $data[$field] = $payload[$field];
            }
        }

        foreach (['positions' => self::POSITION_COLUMNS, 'history' => self::HISTORY_COLUMNS] as $group => $columns) {
            if (isset($data[$group])) {
                $allowed = array_values(array_filter($columns, fn ($column) => in_array($group.'_'.$column, $fields, true)));
                $data[$group] = $allowed ? array_map(fn ($row) => array_intersect_key($row, array_flip($allowed)), $data[$group]) : [];
            }
        }

        return ['display_name' => str_replace(Crypt::decryptString($account->login_encrypted), '••••', $account->display_name), 'status' => self::status($account), 'cached' => self::status($account) !== 'connected',
            'last_synced_at' => $account->last_synced_at ? CarbonImmutable::parse($account->last_synced_at)->utc()->toIso8601String() : null,
            'captured_at' => $snapshot ? CarbonImmutable::parse($snapshot->captured_at)->utc()->toIso8601String() : null,
            'refresh_seconds' => $account->refresh_seconds, 'currency' => $payload['currency'] ?? null, 'data' => $data];
    }
}
