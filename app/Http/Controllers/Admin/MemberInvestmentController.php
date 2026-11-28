<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class MemberInvestmentController extends Controller
{
    public function index(Request $request): View
    {
        $input = $request->validate(['search' => ['nullable', 'string', 'max:100'], 'page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $packages = DB::table('activation_packages')->where('status', 'active')->groupBy('user_id')->selectRaw('user_id,SUM(investment_amount) as principal');
        $stakes = DB::table('staking_positions')->where('status', 'active')->groupBy('user_id')->selectRaw('user_id,SUM(amount-withdrawn_amount) as principal');
        $query = DB::table('users as u')->where('u.role', 'member')
            ->leftJoinSub($packages, 'p', 'p.user_id', '=', 'u.id')
            ->leftJoinSub($stakes, 's', 's.user_id', '=', 'u.id');
        $totals = (clone $query)->selectRaw('COUNT(*) as members,COALESCE(SUM(p.principal),0) as packages,COALESCE(SUM(s.principal),0) as staking')->first();
        $search = trim($input['search'] ?? '');
        if ($search !== '') {
            $query->where(function ($query) use ($search): void {
                $query->whereRaw('LOWER(u.username) LIKE ?', ['%'.mb_strtolower($search).'%'])->orWhereRaw('LOWER(u.name) LIKE ?', ['%'.mb_strtolower($search).'%']);
            });
        }
        $members = $query->select('u.id', 'u.username', 'u.name', 'u.status', 'u.deleted_at')
            ->selectRaw('COALESCE(p.principal,0) as package_principal,COALESCE(s.principal,0) as staking_principal,COALESCE(p.principal,0)+COALESCE(s.principal,0) as total_investment')
            ->orderByDesc('total_investment')->orderBy('u.id')->paginate(25)->withQueryString();

        return view('admin.member-investments', ['members' => $members, 'totals' => $totals, 'totalInvestment' => bcadd((string) $totals->packages, (string) $totals->staking, 8), 'search' => $search]);
    }
}
