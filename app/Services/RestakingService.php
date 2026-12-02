<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class RestakingService
{
    public static function amount(string $amount): void
    {
        if (! preg_match('/\A(?:0|[1-9]\d{0,11})(?:\.0{1,8})?\z/D', $amount) || bccomp($amount, '10', 8) < 0 || bccomp(bcmod($amount, '10', 8), '0', 8) !== 0) {
            throw new RuntimeException('Amount must be a positive multiple of 10 USDT.');
        }
    }

    /** Deposits/transfers are excluded; all prior spending conservatively consumes earnings first. */
    public static function available(User $member): string
    {
        $income = (string) MemberIncomeReportService::entries($member->id)->sum('l.amount');
        $spent = (string) DB::table('financial_ledger')->where('user_id', $member->id)->where('wallet_type', 'available_balance')->where('status', 'completed')->where('amount', '<', 0)->where('entry_type', '!=', 'income_correction_reversal')->sum('amount');
        $refund = (string) DB::table('financial_ledger')->where('user_id', $member->id)->where('wallet_type', 'available_balance')->where('status', 'completed')->where('entry_type', 'withdrawal_refund')->where('amount', '>', 0)->sum('amount');
        $net = bcadd(bcadd($income, $spent, 8), $refund, 8);
        if (bccomp($net, '0', 8) < 0) {
            return '0.00000000';
        }

        return bcadd(bccomp($net, (string) $member->available_balance, 8) > 0 ? (string) $member->available_balance : $net, '0', 8);
    }

    public static function configure(User $admin, bool $enabled, string $minimum, string $maximum): void
    {
        self::amount($minimum);
        self::amount($maximum);
        if (bccomp($maximum, $minimum, 8) < 0) {
            throw new RuntimeException('Maximum must be at least the minimum.');
        }
        DB::transaction(function () use ($admin, $enabled, $minimum, $maximum): void {
            $control = DB::table('restaking_controls')->where('id', 1)->lockForUpdate()->first();
            $actor = User::whereKey($admin->id)->lockForUpdate()->firstOrFail();
            if (! in_array($actor->role, ['admin', 'super_admin'], true) || $actor->status !== 'active' || $actor->is_blocked || $actor->deleted_at) {
                throw new AuthorizationException('Active administrator required.');
            }
            if (! $control) {
                throw new RuntimeException('Restaking controls unavailable.');
            }
            DB::table('restaking_controls')->where('id', 1)->update(['enabled' => $enabled, 'minimum_amount' => $minimum, 'maximum_amount' => $maximum, 'updated_at' => now()]);
            DB::table('member_security_audits')->insert(['actor_id' => $actor->id, 'action' => 'restaking_controls_updated', 'details' => json_encode(['before' => ['enabled' => $control->enabled, 'minimum' => $control->minimum_amount, 'maximum' => $control->maximum_amount], 'after' => ['enabled' => $enabled, 'minimum' => $minimum, 'maximum' => $maximum]], JSON_THROW_ON_ERROR), 'created_at' => now()]);
        }, 3);
    }

    public static function create(User $member, string $amount, string $key): int
    {
        self::amount($amount);
        if (! preg_match('/\A[A-Za-z0-9_-]{16,100}\z/D', $key)) {
            throw new RuntimeException('Invalid restaking request key.');
        }

        return DB::transaction(function () use ($member, $amount, $key): int {
            $policy = DB::table('restaking_controls')->where('id', 1)->lockForUpdate()->first();
            // Match the existing staking lock order before taking the member wallet lock.
            DB::table('staking_controls')->orderBy('id')->lockForUpdate()->first();
            $user = User::whereKey($member->id)->lockForUpdate()->firstOrFail();
            if ($user->role !== 'member' || $user->status !== 'active' || $user->is_blocked || $user->deleted_at) {
                throw new AuthorizationException('Active member required.');
            }
            $prior = DB::table('commission_restakes')->where('request_key', $key)->first();
            if ($prior) {
                if ((int) $prior->user_id !== $user->id || bccomp((string) $prior->amount, $amount, 8) !== 0) {
                    throw new RuntimeException('Restaking request key conflict.');
                }

                return (int) $prior->staking_position_id;
            }
            if (! $policy || ! $policy->enabled) {
                throw new RuntimeException('Restaking is OFF.');
            }
            if (bccomp($amount, (string) $policy->minimum_amount, 8) < 0 || bccomp($amount, (string) $policy->maximum_amount, 8) > 0) {
                throw new RuntimeException('Amount is outside the Admin restaking limits.');
            }
            if (bccomp(self::available($user), $amount, 8) < 0) {
                throw new RuntimeException('Insufficient unspent credited commission.');
            }
            $stakeKey = 'restake_'.hash('sha256', $key);
            if (DB::table('staking_positions')->where('request_key', $stakeKey)->exists()) {
                throw new RuntimeException('Restaking reference conflict.');
            }
            $id = (new StakingService)->create($user->id, $amount, $stakeKey, 'available_balance');
            DB::table('commission_restakes')->insert(['user_id' => $user->id, 'staking_position_id' => $id, 'request_key' => $key, 'amount' => $amount, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('member_security_audits')->insert(['actor_id' => $user->id, 'action' => 'commission_restaked', 'details' => json_encode(['user_id' => $user->id, 'staking_position_id' => $id, 'amount' => $amount], JSON_THROW_ON_ERROR), 'created_at' => now()]);

            return $id;
        }, 3);
    }
}
