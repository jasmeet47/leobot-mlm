import hashlib
import importlib.util
from pathlib import Path
import re
from types import SimpleNamespace as NS
import unittest

ROOT = Path(__file__).parent
spec = importlib.util.spec_from_file_location('beta_start', ROOT / 'beta_start.py')
beta = importlib.util.module_from_spec(spec)
spec.loader.exec_module(beta)


class BetaStartupTests(unittest.TestCase):
    def config(self):
        return {'origin': beta.BETA_ORIGIN, 'connector_id': '46189bac-2e31-437a-8598-5296f82f45b6', 'secret': 'a' * 64, 'terminal_path': 'terminal64.exe'}

    def test_production_and_other_targets_or_extra_credentials_are_rejected(self):
        for origin in ('https://www.lumiflowon.com', 'https://lumiflowon.com', 'http://lumiflowon-beta.onrender.com', 'https://other.example', beta.BETA_ORIGIN + '/api'):
            with self.assertRaises(ValueError):
                beta.beta_config({**self.config(), 'origin': origin})
        with self.assertRaises(ValueError):
            beta.beta_config({**self.config(), 'investor_password': 'MUST-NOT-BE-IN-FILE'})
        self.assertEqual(beta.beta_config(self.config())['origin'], beta.BETA_ORIGIN)

    def test_heartbeat_and_acknowledgement_logs_never_print_credentials(self):
        messages = []

        class FakeTransport:
            def __init__(self, config):
                self.config = config

            def post(self, endpoint, data):
                if endpoint == 'control':
                    return {'requested': True, 'login': '987654321', 'investor_password': 'PRIVATE-CREDENTIAL'}
                return {'accepted': True}

        transport = beta.transport_with_status(NS(Transport=FakeTransport), messages.append)(self.config())
        transport.post('control', {})
        transport.post('snapshot', {'positions': [{}], 'history': [], 'account_login': '987654321', 'password': 'PRIVATE-CREDENTIAL'})
        combined = ' '.join(messages)
        self.assertIn('heartbeat accepted', combined)
        self.assertIn('snapshot accepted by Beta', combined)
        for secret in ('987654321', 'PRIVATE-CREDENTIAL', 'a' * 64):
            self.assertNotIn(secret, combined)
        with self.assertRaises(ValueError):
            transport.post('admin/display', {})
        with self.assertRaises(ValueError):
            beta.transport_with_status(NS(Transport=FakeTransport))({**self.config(), 'origin': 'https://www.lumiflowon.com'})

    def test_shipped_installer_manifest_matches_every_actual_payload_file(self):
        installer = (ROOT / 'Setup-Mt5Beta.ps1').read_text()
        hashes = dict(re.findall(r"'([^']+)' = '([a-f0-9]{64})'", installer))
        self.assertEqual(set(hashes), {'bridge.py', 'beta_start.py', 'requirements.txt', 'windows-constraints.txt'})
        for name, digest in hashes.items():
            self.assertEqual(hashlib.sha256((ROOT / name).read_bytes()).hexdigest(), digest, name)


if __name__ == '__main__':
    unittest.main()
