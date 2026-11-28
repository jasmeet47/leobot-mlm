<?php

namespace App\Http\Middleware;

use App\Services\Mt5BetaAccess;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateMt5Bridge
{
    public function handle(Request $request, Closure $next): Response
    {
        $proxyTls = IpUtils::checkIp((string) $request->server('REMOTE_ADDR'), config('mt5.trusted_proxy_cidrs')) && $request->header('X-Forwarded-Proto') === 'https';
        if (! $request->isSecure() && ! $proxyTls && config('mt5.beta_tls_diagnostics') === true
            && $request->getHost() === 'lumiflowon-beta.onrender.com'
            && app(Mt5BetaAccess::class)->allowed()
            && IpUtils::checkIp((string) $request->server('REMOTE_ADDR'), ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '127.0.0.0/8', 'fc00::/7', '::1/128'])) {
            return response()->json(['message' => 'HTTPS proxy is not configured.'], 400)->header('X-MT5-Beta-Observed-Peer', (string) $request->server('REMOTE_ADDR'))->header('X-MT5-Beta-Observed-Tls', $request->header('X-Forwarded-Proto') === 'https' ? 'forwarded-https' : 'not-forwarded-https')->header('Cache-Control', 'no-store, private');
        }
        abort_unless($request->isSecure() || $proxyTls, 400, 'HTTPS required.');
        abort_if(strlen($request->getContent()) > config('mt5.max_body_bytes') || $request->getQueryString() !== null, 413);
        $key = $request->header('X-MT5-Key', '');
        $time = $request->header('X-MT5-Time', '');
        $nonce = $request->header('X-MT5-Nonce', '');
        $signature = $request->header('X-MT5-Signature', '');
        abort_unless(Str::isUuid($key) && preg_match('/\A\d{10}\z/', $time) && abs(now()->timestamp - (int) $time) <= 60 && preg_match('/\A[a-f0-9]{64}\z/', $nonce) && preg_match('/\A[a-f0-9]{64}\z/', $signature), 401);
        $account = DB::table('mt5_accounts')->where('connector_id', $key)->first();
        abort_unless($account && $account->connector_secret_encrypted, 401);
        try {
            $secret = Crypt::decryptString($account->connector_secret_encrypted);
        } catch (DecryptException) {
            abort(401);
        }
        $canonical = implode("\n", [$request->method(), '/'.$request->path(), $time, $nonce, hash('sha256', $request->getContent())]);
        abort_unless(hash_equals(hash_hmac('sha256', $canonical, $secret), $signature), 401);
        DB::table('mt5_bridge_nonces')->where('expires_at', '<', now())->delete();
        $inserted = DB::table('mt5_bridge_nonces')->insertOrIgnore(['account_id' => $account->id, 'nonce' => $nonce, 'expires_at' => now()->addMinutes(5)]);
        abort_unless($inserted === 1, 409, 'Request replay rejected.');
        $request->attributes->set('mt5_account_id', (int) $account->id);
        $request->attributes->set('mt5_connector_id', $key);

        return $next($request)->header('Cache-Control', 'no-store, private');
    }
}
