<?php

namespace App\Http\Controllers;

use App\Services\CompanyCopyTradingService as Company;
use App\Services\CopyTradingConfigService as Settings;
use App\Services\CopyTradingExecutionService as Execution;
use App\Services\CopyTradingService as Copy;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

final class CopyTradingController extends Controller
{
    public function member(Request $request): View
    {
        Copy::member($request->user());
        $accounts = DB::table('copy_accounts')->where('user_id', $request->user()->id)->orderByDesc('id')->get(['id', 'broker_id', 'account_type', 'status', 'heartbeat_at']);
        $verification = DB::table('copy_verifications')->whereIn('account_id', $accounts->pluck('id'))->orderByDesc('id')->get(['account_id', 'status', 'country', 'expires_at'])->unique('account_id')->keyBy('account_id');
        foreach ($accounts as $account) {
            $record = $verification->get($account->id);
            $account->verification_country = $record?->country;
            $account->verification_state = $account->status;
            if ($account->status === 'verified' && (! $record || $record->status !== 'verified' || CarbonImmutable::parse($record->expires_at)->lte(now()))) {
                $account->verification_state = $record && $record->status === 'rejected' ? 'rejected' : 'expired';
            }
        }

        return view('member.copy-trading', [
            'settings' => DB::table('copy_trading_settings')->where('id', 1)->first(),
            'brokers' => DB::table('copy_brokers')->orderBy('id')->get(['id', 'name', 'enabled', 'ib_policy', 'referral_url', 'official_domains', 'adapter_key', 'fee_disclosure', 'allowed_countries']),
            'masters' => DB::table('copy_masters')->get(['id', 'broker_id', 'name', 'strategy_id', 'account_type', 'enabled']),
            'accounts' => $accounts,
            'subscriptions' => DB::table('copy_subscriptions')->whereIn('account_id', DB::table('copy_accounts')->where('user_id', $request->user()->id)->select('id'))->get()->keyBy('account_id'),
            'positions' => DB::table('copy_positions')->whereIn('subscription_id', DB::table('copy_subscriptions as s')->join('copy_accounts as a', 'a.id', '=', 's.account_id')->where('a.user_id', $request->user()->id)->select('s.id'))->orderByDesc('id')->limit(50)->get(['subscription_id', 'symbol', 'direction', 'lot', 'status', 'stop_loss', 'take_profit', 'created_at']),
        ]);
    }

    public function admin(Request $request): View
    {
        Settings::admin($request->user());

        return view('admin.copy-trading', [
            'settings' => DB::table('copy_trading_settings')->where('id', 1)->first(),
            'brokers' => DB::table('copy_brokers')->select(['id', 'code', 'name', 'enabled', 'ib_policy', 'partner_id', 'referral_url', 'official_domains', 'platforms', 'adapter_key', 'symbol_map', 'fee_disclosure', 'allowed_countries', 'compliance_approved', 'compliance_reference', 'compliance_expires_at', 'instrument_specs'])->selectRaw('api_secret_encrypted IS NOT NULL as has_secret')->orderBy('id')->get(),
            'masters' => DB::table('copy_masters')->get(['id', 'broker_id', 'name', 'strategy_id', 'enabled', 'account_type']),
            'accounts' => DB::table('copy_accounts as a')->join('users as u', 'u.id', '=', 'a.user_id')->select(['a.id', 'a.user_id', 'a.broker_id', 'a.account_type', 'a.status', 'a.heartbeat_at', 'u.username'])->orderByDesc('a.id')->limit(100)->get(),
            'evidence' => DB::table('copy_verifications')->orderByDesc('id')->limit(50)->get(['id', 'account_id', 'submitted_by', 'reviewed_by', 'status', 'source_type', 'record_reference', 'expires_at']),
            'operations' => DB::table('copy_operations')->orderByDesc('id')->limit(30)->get(['id', 'subscription_id', 'action', 'status', 'attempts', 'last_error', 'updated_at']),
            'audits' => DB::table('copy_audits')->orderByDesc('id')->limit(30)->get(['actor_id', 'action', 'subject_type', 'subject_id', 'created_at']),
        ]);
    }

    private function run(Request $request, callable $callback): RedirectResponse
    {
        $data = $request->all();
        // Never flash credentials/account identifiers into an HTTP error/session.
        foreach (['api_token', 'account_reference'] as $key) {
            $request->request->remove($key);
            if ($request->isJson()) {
                $request->json()->remove($key);
            }
        }
        try {
            $callback($data);
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        } catch (QueryException) {
            return back()->withErrors(['copy_trading' => 'The copy request could not be saved safely. Refresh and retry using the same request reference.']);
        } catch (RuntimeException $e) {
            return back()->withErrors(['copy_trading' => $e->getMessage()]);
        } catch (Throwable) {
            return back()->withErrors(['copy_trading' => 'Operation unavailable; no successful broker connection or execution is confirmed.']);
        }

        return back()->with('status', 'Copy Trading request recorded. Sandbox results are simulated; this does not confirm a live broker subscription.');
    }

    public function controls(Request $r): RedirectResponse
    {
        return $this->run($r, function (array $d) use ($r): void {
            $v = validator($d, ['enabled' => 'required|boolean', 'mandatory_ib' => 'required|boolean', 'emergency_paused' => 'required|boolean'])->validate();
            Settings::settings($r->user(), (bool) $v['enabled'], (bool) $v['mandatory_ib'], (bool) $v['emergency_paused']);
        });
    }

    public function broker(Request $r, ?int $id = null): RedirectResponse
    {
        return $this->run($r, function (array $d) use ($r, $id): void {
            foreach (['official_domains', 'platforms', 'allowed_countries'] as $key) {
                if (is_string($d[$key] ?? null)) {
                    $d[$key] = array_values(array_filter(array_map('trim', explode(',', $d[$key]))));
                }
            }
            if (is_string($d['symbol_map'] ?? null)) {
                try {
                    $d['symbol_map'] = json_decode($d['symbol_map'], true, 512, JSON_THROW_ON_ERROR);
                } catch (Throwable) {
                    throw ValidationException::withMessages(['symbol_map' => 'Symbol mapping must be a JSON object.']);
                }
            }
            Settings::broker($r->user(), $id, $d);
        });
    }

    public function master(Request $r, int $broker): RedirectResponse
    {
        return $this->run($r, fn (array $d) => Settings::master($r->user(), $broker, $d));
    }

    public function account(Request $r, int $broker): RedirectResponse
    {
        return $this->run($r, fn (array $d) => Copy::account($r->user(), $broker, $d));
    }

    public function prepare(Request $r, int $account): RedirectResponse
    {
        return $this->run($r, function (array $d) use ($r, $account): void {
            foreach (['master_id', 'mode', 'fixed_lot', 'max_lot', 'max_drawdown_percent', 'daily_loss_percent'] as $key) {
                if (array_key_exists($key, $d)) {
                    throw new RuntimeException('Trading configuration is controlled by the company.');
                }
            }
            $sub = Company::prepare($r->user(), $account);
            Copy::connect($r->user(), $sub);
        });
    }

    public function company(Request $r): RedirectResponse
    {
        return $this->run($r, fn (array $d) => Company::configure($r->user(), $d));
    }

    public function instruments(Request $r, int $broker): RedirectResponse
    {
        return $this->run($r, function (array $d) use ($r, $broker): void {
            $specs = json_decode($d['instrument_specs'] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
            Company::specifications($r->user(), $broker, $specs);
        });
    }

    public function connect(Request $r, int $sub): RedirectResponse
    {
        return $this->run($r, fn () => Copy::connect($r->user(), $sub));
    }

    public function activate(Request $r, int $sub): RedirectResponse
    {
        return $this->run($r, fn (array $d) => Copy::activate($r->user(), $sub, $d));
    }

    public function pause(Request $r, int $sub): RedirectResponse
    {
        return $this->run($r, fn () => Copy::control($r->user(), $sub, 'paused'));
    }

    public function stop(Request $r, int $sub): RedirectResponse
    {
        return $this->run($r, fn () => Copy::control($r->user(), $sub, 'stopped'));
    }

    public function evidence(Request $r, int $account): RedirectResponse
    {
        return $this->run($r, fn (array $d) => Copy::evidence($r->user(), $account, $d));
    }

    public function review(Request $r, int $evidence): RedirectResponse
    {
        return $this->run($r, function (array $d) use ($r, $evidence): void {
            $v = validator($d, ['approve' => 'required|boolean', 'independent_review_confirmed' => 'required|accepted'])->validate();
            Copy::review($r->user(), $evidence, (bool) $v['approve']);
        });
    }

    public function masterEnabled(Request $r, int $master): RedirectResponse
    {
        return $this->run($r, function (array $d) use ($r, $master): void {
            $v = validator($d, ['enabled' => 'required|boolean'])->validate();
            Settings::masterEnabled($r->user(), $master, (bool) $v['enabled']);
        });
    }

    public function reconcile(Request $r, int $operation): RedirectResponse
    {
        return $this->run($r, fn () => Execution::reconcileOnly($r->user(), $operation));
    }

    public function heartbeat(Request $r, int $account): RedirectResponse
    {
        return $this->run($r, function (array $d) use ($r, $account): void {
            if (is_string($d['quotes'] ?? null)) {
                $d['quotes'] = json_decode($d['quotes'], true, 512, JSON_THROW_ON_ERROR);
            }
            Copy::sandboxHeartbeat($r->user(), $account, $d);
        });
    }

    public function signal(Request $r, int $master): RedirectResponse
    {
        return $this->run($r, function (array $d) use ($r, $master): void {
            $v = validator($d, ['external_key' => 'required|string|max:100'])->validate();
            Execution::signal($r->user(), $master, $v['external_key'], $d);
        });
    }
}
