import os
import subprocess
import tempfile
import unittest
from pathlib import Path


class SchedulerCooldownTests(unittest.TestCase):
    def test_trading_cooldown_keeps_independent_steps(self):
        script = (Path(__file__).resolve().parents[1] / "bin/inventory-sync.sh").read_text()
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / "sync-reports").mkdir()
            (root / "ebay-trading-cooldown-until").write_text("9999999999")
            script = script.replace("/opt/smart-discord-ops/state", str(root))
            script = script.replace("/opt/smart/tools", str(root))
            script = script.replace("/usr/bin/python3", "/bin/echo")
            script = script.replace('find "$reports" -type f -name "*.json" -mtime +14 -delete', 'find "$reports" -type f -name "*.json" -mtime +14 -print')
            result = subprocess.run(["bash", "-c", script], capture_output=True, text=True,
                                    env={**os.environ, "HOSTINGER_SYNC_ENABLE": "1", "HOSTINGER_CATALOG_UNIT_ID": "24"}, check=True)
            for step in ("sold-sync", "hostinger-sync", "quantity-sync"):
                self.assertIn(f"start {step}", result.stdout)
            for step in ("trading-import", "best-offer-sync", "buyer-cs", "listing-compliance"):
                self.assertNotIn(f"start {step}", result.stdout)
            result = subprocess.run(["bash", "-c", script], capture_output=True, text=True,
                                    env={**os.environ, "HOSTINGER_SYNC_ENABLE": "1",
                                         "HOSTINGER_SYNC_BATCH_ENABLE": "1", "HOSTINGER_SYNC_BATCH_SIZE": "5",
                                         "HOSTINGER_CATALOG_UNIT_ID": "24"}, check=True)
            self.assertIn("--catalog-batch --apply --batch-size 5", result.stdout)
            self.assertNotIn("--unit-id 24", result.stdout)


if __name__ == "__main__":
    unittest.main()
