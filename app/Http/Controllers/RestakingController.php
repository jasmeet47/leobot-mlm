<?php

namespace App\Http\Controllers;

use App\Services\RestakingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class RestakingController extends Controller
{
    public function member(Request $request): View
    {
        return view('member.restaking', ['member' => $request->user(), 'policy' => DB::table('restaking_controls')->where('id', 1)->first(), 'available' => RestakingService::available($request->user()), 'history' => DB::table('commission_restakes')->where('user_id', $request->user()->id)->orderByDesc('id')->paginate(20)]);
    }

    public function admin(): View
    {
        return view('admin.restaking', ['policy' => DB::table('restaking_controls')->where('id', 1)->first()]);
    }

    public function save(Request $request): RedirectResponse
    {
        $d = $request->validate(['enabled' => 'required|boolean', 'minimum' => 'required|string|max:30', 'maximum' => 'required|string|max:30']);
        try {
            RestakingService::configure($request->user(), (bool) $d['enabled'], $d['minimum'], $d['maximum']);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['restaking' => $e->getMessage()]);
        }

        return back()->with('status', 'Restaking settings saved.');
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate(['amount' => 'required|string|max:30', 'request_key' => 'required|string|max:100']);
        try {
            RestakingService::create($request->user(), $d['amount'], $d['request_key']);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['restaking' => $e->getMessage()]);
        }

        return redirect()->route('member.restaking')->with('status', 'Commission restaked successfully.');
    }
}
