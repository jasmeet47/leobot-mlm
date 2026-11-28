<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\Support\FinancialSeedState;
use Tests\TestCase;

final class AdminMemberInvestmentTest extends TestCase
{
    use DatabaseTruncation;

    protected function beforeTruncatingDatabase(): void
    {
        FinancialSeedState::captureIfNeeded();
    }

    protected function afterTruncatingDatabase(): void
    {
        FinancialSeedState::restoreOrCapture();
    }

    public function test_report_aggregates_each_member_once_and_search_preserves_global_totals_without_writes(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $member = User::factory()->create(['role' => 'member', 'status' => 'inactive', 'username' => 'TXINVEST', 'name' => '<b>Investor</b>']);
        foreach ([['50.12345678', 'active'], ['20', 'active'], ['1000', 'inactive']] as $i => [$amount, $status]) {
            DB::table('activation_packages')->insert(['user_id' => $member->id, 'activation_key' => 'investment-package-'.$i, 'investment_amount' => $amount, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach ([[$member->id, '100', '30', 'active'], [$member->id, '50', '10', 'active'], [$member->id, '500', '500', 'closed'], [$admin->id, '2000', '0', 'active']] as $i => [$user, $amount, $withdrawn, $status]) {
            DB::table('staking_positions')->insert(['user_id' => $user, 'amount' => $amount, 'withdrawn_amount' => $withdrawn, 'request_key' => 'investment-stake-'.$i, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        }
        $before = DB::table('staking_positions')->orderBy('id')->get()->toJson();
        $url = route('admin.member-investments');
        $response = $this->actingAs($admin)->get($url.'?search=txinvest')->assertOk();
        $response->assertSee('180.12345678')->assertSee('TXINVEST')->assertSee('&lt;b&gt;Investor&lt;/b&gt;', false)->assertDontSee('<b>Investor</b>', false);
        $response->assertSee('110.00000000');
        $this->assertSame(1, substr_count($response->getContent(), '<td>TXINVEST</td>'));
        $this->get($url.'?search=nomatch')->assertOk()->assertSee('180.12345678')->assertSee('No matching members found.');
        $this->get($url.'?search='.str_repeat('a', 101))->assertSessionHasErrors('search');
        $this->assertSame($before, DB::table('staking_positions')->orderBy('id')->get()->toJson());
        $this->assertDatabaseCount('financial_ledger', 0);
    }

    public function test_investment_report_requires_authorized_admin_and_handles_zero_investment(): void
    {
        $url = route('admin.member-investments');
        $this->get($url)->assertRedirect();
        $member = User::factory()->create(['role' => 'member', 'status' => 'active']);
        $this->actingAs($member)->get($url)->assertForbidden();
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->actingAs($admin)->get($url)->assertOk()->assertSee('0.00000000');
        $admin->forceFill(['is_blocked' => true])->save();
        $this->get($url)->assertForbidden();
    }
}
