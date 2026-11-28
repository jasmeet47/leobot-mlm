import importlib.util
from datetime import datetime, timezone
from pathlib import Path
from types import SimpleNamespace as NS
import unittest
from unittest.mock import patch

spec = importlib.util.spec_from_file_location("mt5_bridge", Path(__file__).with_name("bridge.py"))
bridge = importlib.util.module_from_spec(spec)
spec.loader.exec_module(bridge)


class FakeMT5:
    DEAL_TYPE_BUY, DEAL_TYPE_SELL = 0, 1
    DEAL_ENTRY_OUT, DEAL_ENTRY_INOUT, DEAL_ENTRY_OUT_BY = 1, 2, 3
    POSITION_TYPE_BUY, POSITION_TYPE_SELL = 0, 1

    def __init__(self, allowed=False):
        self.info = NS(login=123456789, server="Broker-Demo", trade_allowed=allowed, currency="USD", balance=100, equity=102, profit=2, margin=0, margin_free=102, margin_level=0)

    def account_info(self):
        return self.info

    def terminal_info(self):
        return NS(connected=True)

    def positions_get(self):
        return [NS(ticket=42, symbol="EURUSD", type=0, volume=0.01, price_open=1.1, price_current=1.2, sl=0, tp=0, profit=2)]

    def history_deals_get(self, start, end):
        base = dict(ticket=1, symbol="EURUSD", volume=0.01, price=1.2, time=int(end.timestamp()), entry=1, swap=0, commission=-1, fee=0)
        return [NS(**base, type=0, profit=10), NS(**{**base, "ticket": 2}, type=2, profit=10000)]


class BridgeTests(unittest.TestCase):
    def setUp(self):
        self.control = {"login": "123456789", "broker_server": "Broker-Demo", "revision": 1}

    def test_collect_has_only_read_only_data_and_excludes_broker_deposits(self):
        payload = bridge.collect(FakeMT5(), self.control, 1, datetime(2026, 11, 28, 12, tzinfo=timezone.utc))
        self.assertEqual(payload["daily_profit"], "9.00000000")
        self.assertEqual(payload["weekly_profit"], "9.00000000")
        self.assertEqual(payload["monthly_profit"], "9.00000000")
        self.assertEqual(payload["positions"][0]["direction"], "buy")
        self.assertIsNone(payload["margin_level"])
        self.assertNotIn("login", payload)
        self.assertNotIn("investor_password", payload)
        self.assertEqual(len(payload["history"]), 1)

    def test_master_access_and_mismatched_identity_are_rejected(self):
        with self.assertRaises(PermissionError):
            bridge.collect(FakeMT5(allowed=True), self.control, 1)
        with self.assertRaises(PermissionError):
            bridge.collect(FakeMT5(), {**self.control, "login": "9999"}, 1)

    def test_network_and_numbers_fail_closed(self):
        for value in (float("nan"), float("inf")):
            with self.assertRaises(RuntimeError):
                bridge.money(value)
        for origin in ("http://example.com", "https://user:secret@example.com", "https://example.com/path", "https://example.com?token=secret"):
            with self.assertRaises(ValueError):
                bridge.validate_config({"origin": origin, "secret": "a" * 64})

    def test_no_trading_operations_are_called_by_collector(self):
        # This fake exposes no order APIs: collection must succeed without them.
        self.assertTrue(bridge.collect(FakeMT5(), self.control, 1)["read_only"])

    def test_transport_failures_are_redacted_and_retries_are_bounded(self):
        fake = FakeMT5()
        fake.shutdown = lambda: None
        transport = NS(post=lambda *args: (_ for _ in ()).throw(RuntimeError("DO-NOT-LOG-PRIVATE-CREDENTIAL")))
        config = {"origin": "https://beta.example.test", "secret": "a" * 64}
        waits = []

        def stop_after_retry(seconds):
            waits.append(seconds)
            if len(waits) == 7:
                raise KeyboardInterrupt()

        with patch.object(bridge, "Transport", return_value=transport), patch.object(bridge.time, "sleep", side_effect=stop_after_retry):
            with self.assertLogs(level="WARNING") as logs:
                with self.assertRaises(KeyboardInterrupt):
                    bridge.run(config, fake)
        self.assertNotIn("DO-NOT-LOG", " ".join(logs.output))
        self.assertEqual(waits, [15, 15, 15, 16, 32, 60, 60])


if __name__ == "__main__":
    unittest.main()
