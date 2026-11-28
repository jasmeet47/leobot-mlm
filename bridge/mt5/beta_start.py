"""Beta-only Windows startup wrapper around the shipped read-only bridge."""
from __future__ import annotations
import argparse
from datetime import datetime, timezone
import importlib.util
import json
from pathlib import Path
import sys
import time
import uuid

BETA_ORIGIN = "https://lumiflowon-beta.onrender.com"


def load_bridge():
    spec = importlib.util.spec_from_file_location("lumiflowon_bridge", Path(__file__).with_name("bridge.py"))
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def beta_config(config):
    if set(config) != {"origin", "connector_id", "secret", "terminal_path"}:
        raise ValueError("Invalid private connector configuration")
    if config["origin"].rstrip("/") != BETA_ORIGIN:
        raise ValueError("Only the isolated Beta origin is allowed")
    uuid.UUID(config["connector_id"])
    if len(config["secret"]) != 64 or any(c not in "0123456789abcdef" for c in config["secret"]):
        raise ValueError("Invalid connector credential")
    return config


def transport_with_status(bridge, emit=print):
    base = bridge.Transport

    class BetaTransport(base):
        def __init__(self, config):
            super().__init__(beta_config(config))
            self.last_heartbeat_report = None

        def post(self, endpoint, data):
            if endpoint not in {"control", "snapshot", "failure"}:
                raise ValueError("Read-only endpoint required")
            result = super().post(endpoint, data)
            if endpoint == "control":
                if not isinstance(result.get("requested"), bool):
                    raise RuntimeError("Invalid Beta control response")
                if self.last_heartbeat_report is None or time.monotonic() - self.last_heartbeat_report >= 60:
                    emit("Beta HTTPS authentication/heartbeat accepted. " + (
                        "Read-only sync requested by Beta Admin." if result["requested"] else
                        "Waiting for Beta Admin: Test Connection, then Connect after verification."))
                    self.last_heartbeat_report = time.monotonic()
            elif endpoint == "snapshot":
                if result.get("accepted") is not True:
                    raise RuntimeError("Snapshot not acknowledged")
                emit("Read-only MT5 snapshot accepted by Beta at " + datetime.now(timezone.utc).isoformat(timespec="seconds") +
                     "; positions=" + str(len(data["positions"])) + "; closing deals=" + str(len(data["history"])) +
                     ". Compare the account metrics privately with your MT5 terminal; no income distribution was run.")
            elif result.get("accepted") is True:
                emit("Beta received a safe connection-failure status. Check the Beta Admin status panel; no secrets were logged.")
            return result

    return BetaTransport


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--config", required=True)
    args = parser.parse_args()
    try:
        with open(args.config, encoding="utf-8-sig") as handle:
            config = beta_config(json.load(handle))
        if not Path(config["terminal_path"]).is_file():
            raise ValueError("MT5 terminal missing")
        import MetaTrader5 as mt5
        bridge = load_bridge()
        bridge.Transport = transport_with_status(bridge)
        print("LumiFlowOn MT5 BETA ONLY. Production and public display settings are never changed by this program.")
        print("Read-only terminal checks, signed HTTPS snapshots and heartbeats are active. Ctrl+C stops this local process.")
        bridge.run(config, mt5)
        return 0
    except KeyboardInterrupt:
        print("Local bridge stopped. Beta will mark old snapshots stale; Production settings were not changed.")
        return 0
    except Exception:
        # Never print the exception/configuration/SDK error tuples: they may contain credentials.
        print("Beta bridge could not start. Check the private file, MT5 installation and Beta setup guide. No secret was printed.", file=sys.stderr)
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
