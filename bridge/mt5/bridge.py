"""Owner-operated Windows MT5 investor bridge. No trading operation is implemented."""
from __future__ import annotations
import argparse
from datetime import datetime, timedelta, timezone
from decimal import Decimal
import hashlib
import hmac
import json
import logging
import secrets
import ssl
import time
import urllib.error
import urllib.parse
import urllib.request


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        raise RuntimeError("redirect_rejected")


def validate_config(config):
    url = urllib.parse.urlsplit(config["origin"])
    if url.scheme != "https" or not url.hostname or url.username or url.password or url.query or url.fragment or url.path not in ("", "/"):
        raise ValueError("HTTPS origin required")
    if len(config["secret"]) != 64 or any(c not in "0123456789abcdef" for c in config["secret"]):
        raise ValueError("Invalid bridge credential")
    return config


class Transport:
    def __init__(self, config):
        self.config = validate_config(config)
        self.opener = urllib.request.build_opener(NoRedirect(), urllib.request.HTTPSHandler(context=ssl.create_default_context()))

    def post(self, endpoint, data):
        path = "/api/mt5-bridge/" + endpoint
        body = json.dumps(data, separators=(",", ":"), allow_nan=False).encode()
        if len(body) > 524288:
            raise RuntimeError("snapshot_too_large")
        timestamp, nonce = str(int(time.time())), secrets.token_hex(32)
        canonical = "\n".join(("POST", path, timestamp, nonce, hashlib.sha256(body).hexdigest()))
        signature = hmac.new(self.config["secret"].encode(), canonical.encode(), hashlib.sha256).hexdigest()
        request = urllib.request.Request(self.config["origin"].rstrip("/") + path, data=body, headers={
            "Content-Type": "application/json", "Accept": "application/json", "X-MT5-Key": self.config["connector_id"],
            "X-MT5-Time": timestamp, "X-MT5-Nonce": nonce, "X-MT5-Signature": signature}, method="POST")
        with self.opener.open(request, timeout=20) as response:
            # Never log response bodies: control responses contain investor credentials.
            return json.loads(response.read(524289))


def money(value):
    number = Decimal(str(value))
    if not number.is_finite() or abs(number) >= Decimal("100000000000000"):
        raise RuntimeError("invalid_terminal_number")
    return format(number.quantize(Decimal("0.00000001")), "f")


def iso(timestamp):
    return datetime.fromtimestamp(timestamp, timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


def verify_read_only(info, login, server):
    return info is not None and info.login == int(login) and info.server == server and info.trade_allowed is False


def collect(mt5, control, sequence, now=None):
    info = mt5.account_info()
    if not verify_read_only(info, control["login"], control["broker_server"]):
        raise PermissionError("unsafe_account")
    terminal = mt5.terminal_info()
    if terminal is None or not terminal.connected:
        raise RuntimeError("terminal_offline")
    now = now or datetime.now(timezone.utc)
    positions = mt5.positions_get()
    deals = mt5.history_deals_get(now - timedelta(days=90), now)
    if positions is None or deals is None or len(positions) > 500 or len(deals) > 100000:
        raise RuntimeError("data_unavailable")
    day = now.replace(hour=0, minute=0, second=0, microsecond=0)
    week, month = day - timedelta(days=day.weekday()), day.replace(day=1)
    starts = {"daily_profit": day.timestamp(), "weekly_profit": week.timestamp(), "monthly_profit": month.timestamp()}
    totals = {key: Decimal(0) for key in starts}
    history = []
    for deal in deals:
        if deal.type not in (mt5.DEAL_TYPE_BUY, mt5.DEAL_TYPE_SELL):
            continue  # Broker deposits, withdrawals, balance credits and non-trade deals are never profit.
        net = sum((Decimal(str(getattr(deal, k, 0))) for k in ("profit", "swap", "commission", "fee")), Decimal(0))
        for key, start in starts.items():
            if start <= deal.time <= now.timestamp():
                totals[key] += net
        if deal.entry in (mt5.DEAL_ENTRY_OUT, mt5.DEAL_ENTRY_INOUT, mt5.DEAL_ENTRY_OUT_BY):
            history.append({"ticket": str(deal.ticket), "symbol": deal.symbol, "direction": "buy" if deal.type == mt5.DEAL_TYPE_BUY else "sell",
                            "lot_size": money(deal.volume), "price": money(deal.price), "closed_at": iso(deal.time), "profit": money(net)})
    rows = []
    for position in positions:
        if position.type not in (mt5.POSITION_TYPE_BUY, mt5.POSITION_TYPE_SELL):
            raise RuntimeError("data_unavailable")
        rows.append({"ticket": str(position.ticket), "symbol": position.symbol, "direction": "buy" if position.type == mt5.POSITION_TYPE_BUY else "sell",
                     "lot_size": money(position.volume), "open_price": money(position.price_open), "current_price": money(position.price_current),
                     "stop_loss": money(position.sl), "take_profit": money(position.tp), "profit": money(position.profit)})
    # Recheck immediately before emitting: never publish a session that switched back to master access.
    if not verify_read_only(mt5.account_info(), control["login"], control["broker_server"]):
        raise PermissionError("unsafe_account")
    payload = {"sequence": sequence, "revision": control["revision"], "read_only": True, "trade_allowed": False,
               "login_digest": hashlib.sha256(str(control["login"]).encode()).hexdigest(),
               "server_digest": hashlib.sha256(control["broker_server"].encode()).hexdigest(), "captured_at": iso(now.timestamp()),
               "currency": info.currency, "balance": money(info.balance), "equity": money(info.equity), "floating_profit": money(info.profit),
               "used_margin": money(info.margin), "free_margin": money(info.margin_free),
               "margin_level": money(info.margin_level) if info.margin else None, "positions": rows,
               "history": sorted(history, key=lambda d: (d["closed_at"], int(d["ticket"])), reverse=True)[:1000]}
    payload.update({key: money(value) for key, value in totals.items()})
    return payload


def run(config, mt5, once=False):
    transport, delay, failures = Transport(config), 15, 0
    try:
        while True:
            try:
                control = transport.post("control", {})
                delay = int(control["refresh_seconds"])
                if delay not in (5, 10, 15, 30, 60):
                    raise RuntimeError("invalid_control")
                if not control["requested"]:
                    mt5.shutdown()
                else:
                    if not mt5.initialize(config["terminal_path"]) or not mt5.login(int(control["login"]), password=control["investor_password"], server=control["broker_server"]):
                        transport.post("failure", {"reason": "login_failed"})
                        mt5.shutdown()
                    else:
                        try:
                            payload = collect(mt5, control, int(control["last_sequence"]) + 1)
                            transport.post("snapshot", payload)
                        except PermissionError:
                            transport.post("failure", {"reason": "unsafe_account"})
                            mt5.shutdown()
                        except (RuntimeError, ValueError, ArithmeticError):
                            transport.post("failure", {"reason": "data_unavailable"})
                            mt5.shutdown()
                failures = 0
            except Exception as error:
                # Includes TLS, timeouts, HTTP rejection and terminal failures. Never print exception data, keys or MT5 error tuples.
                failures += 1
                if isinstance(error, urllib.error.HTTPError) and error.code == 429:
                    # Our Laravel limiter uses a one-minute window. Never log HTTP response bodies.
                    try:
                        retry_after = int(error.headers.get("Retry-After", "60"))
                    except (TypeError, ValueError):
                        retry_after = 60
                    delay = max(delay, min(60, max(1, retry_after)))
                logging.warning("Bridge sync unavailable; cached website data will expire.")
                mt5.shutdown()
            if once:
                break
            time.sleep(min(60, max(delay, 2 ** min(failures, 6))))
    finally:
        mt5.shutdown()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--config", required=True, help="Private provisioning JSON file")
    parser.add_argument("--once", action="store_true")
    args = parser.parse_args()
    with open(args.config, encoding="utf-8") as handle:
        config = validate_config(json.load(handle))
    import MetaTrader5 as mt5  # Official Windows-only Python package, not a paid API.
    run(config, mt5, args.once)


if __name__ == "__main__":
    main()
