<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\RestakingService;
use App\Services\WalletService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class RestakingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['leobot.staking_enabled' => true, 'leobot.production_financial_approval' => true, 'leobot_auth.member_pin_required' => false]);
        DB::table('staking_controls')->where('id', 1)->update(['enabled' => true]);
    }

    private function funded(): User
    {
        $u = User::factory()->create(['role' => 'member', 'status' => 'active', 'available_balance' => '0', 'activation_balance' => '0']);
        WalletService::credit($u->id, 'available_balance', '100', 'generation_income_settlement', 'restake_test_income_'.$u->id);

        return $u->fresh();
    }

    private function enable(): User
    {
        $a = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        RestakingService::configure($a, true, '10', '100');

        return $a;
    }

    public function test_commission_moves_to_principal_once_and_history_is_member_scoped(): void
    {
        $a = $this->enable();
        $u = $this->funded();
        $id = RestakingService::create($u, '20', 'restake_request_0001');
        $this->assertSame($id, RestakingService::create($u, '20.00000000', 'restake_request_0001'));
        $this->assertSame('80.00000000', $u->fresh()->available_balance);
        $this->assertSame('80.00000000', RestakingService::available($u->fresh()));
        $this->assertDatabaseCount('staking_positions', 1);
        $this->assertDatabaseCount('commission_restakes', 1);
        $this->assertDatabaseHas('financial_ledger', ['reference_id' => $id, 'wallet_type' => 'staking_principal', 'amount' => '20']);
        $this->actingAs($u)->get(route('member.restaking'))->assertOk()->assertSee('20.00000000');
        $other = User::factory()->create(['role' => 'member', 'status' => 'active']);
        $this->actingAs($other)->get(route('member.restaking'))->assertOk()->assertSee('No restakes yet.');
        $this->actingAs($a)->get(route('admin.restaking'))->assertOk()->assertSee('Save Restaking Settings');
    }

    #[DataProvider('badAmounts')]
    public function test_invalid_amounts_never_debit(string $amount): void
    {
        $this->enable();
        $u = $this->funded();
        try {
            RestakingService::create($u, $amount, 'restake_request_0002');
            $this->fail('Invalid accepted');
        } catch (RuntimeException) {
            $this->assertSame('100.00000000', $u->fresh()->available_balance);
            $this->assertDatabaseCount('commission_restakes', 0);
        }
    }

    public static function badAmounts(): array
    {
        return [['0'], ['-10'], ['15'], ['10.01'], ['1e2'], ["10\n"], ['1000000000000'], ['110']];
    }

    public function test_admin_limits_and_default_off_and_existing_financial_gates(): void
    {
        $u = $this->funded();
        $this->actingAs($u)->post(route('member.restaking.store'), ['amount' => '10', 'request_key' => 'restake_request_0003'])->assertSessionHasErrors('restaking');
        $a = $this->enable();
        RestakingService::configure($a, true, '20', '50');
        $this->actingAs($u)->post(route('member.restaking.store'), ['amount' => '10', 'request_key' => 'restake_request_0003'])->assertSessionHasErrors('restaking');
        config(['leobot.production_financial_approval' => false]);
        $this->actingAs($u)->post(route('member.restaking.store'), ['amount' => '20', 'request_key' => 'restake_request_0003'])->assertSessionHasErrors('restaking');
        $this->assertDatabaseCount('staking_positions', 0);
        $this->assertSame('100.00000000', $u->fresh()->available_balance);
    }

    public function test_deposit_and_spent_income_cannot_be_restaked_and_refunded_hold_is_restored(): void
    {
        $this->enable();
        $u = $this->funded();
        WalletService::debit($u->id, 'available_balance', '90', 'withdrawal_hold', 'restake_test_hold');
        WalletService::credit($u->id, 'available_balance', '100', 'verified_deposit', 'restake_test_deposit');
        $this->assertSame('10.00000000', RestakingService::available($u->fresh()));
        try {
            RestakingService::create($u, '20', 'restake_request_0004');
            $this->fail('Spent income accepted');
        } catch (RuntimeException) {
            $this->assertDatabaseCount('commission_restakes', 0);
        }
        WalletService::credit($u->id, 'available_balance', '90', 'withdrawal_refund', 'restake_test_refund');
        $this->assertSame('100.00000000', RestakingService::available($u->fresh()));
    }

    public function test_replay_conflicts_and_second_request_cannot_overspend(): void
    {
        $this->enable();
        $u = $this->funded();
        RestakingService::create($u, '80', 'restake_request_0005');
        foreach ([['20', 'restake_request_0005'], ['30', 'restake_request_0006']] as [$amount,$key]) {
            try {
                RestakingService::create($u, $amount, $key);
                $this->fail('Conflict accepted');
            } catch (RuntimeException) {
                $this->assertSame('20.00000000', $u->fresh()->available_balance);
            }
        }
        $this->assertDatabaseCount('commission_restakes', 1);
    }

    public function test_admin_routes_reject_members_and_member_routes_reject_admins(): void
    {
        $a = $this->enable();
        $u = $this->funded();
        $this->actingAs($u)->get(route('admin.restaking'))->assertForbidden();
        $this->actingAs($u)->post(route('admin.restaking.save'), ['enabled' => 1, 'minimum' => '10', 'maximum' => '100'])->assertForbidden();
        $this->actingAs($a)->get(route('member.restaking'))->assertForbidden();
        $this->actingAs($a)->post(route('member.restaking.store'), ['amount' => '10', 'request_key' => 'restake_request_0007'])->assertForbidden();
    }

    public function test_history_failure_rolls_back_wallet_and_stake(): void
    {
        $this->enable();
        $u = $this->funded();
        DB::unprepared("CREATE FUNCTION pg_temp.fail_restake() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'test rollback'; END; $$; CREATE TRIGGER fail_restake BEFORE INSERT ON commission_restakes FOR EACH ROW EXECUTE FUNCTION pg_temp.fail_restake();");
        try {
            RestakingService::create($u, '10', 'restake_request_0008');
            $this->fail('Expected rollback');
        } catch (QueryException) {
            $this->assertSame('100.00000000', $u->fresh()->available_balance);
            $this->assertDatabaseCount('staking_positions', 0);
            $this->assertDatabaseCount('financial_ledger', 1);
        }
    }
}
