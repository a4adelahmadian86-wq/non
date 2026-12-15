from __future__ import annotations

import importlib.util
import unittest
from pathlib import Path


SCRIPT_PATH = Path(__file__).resolve().parents[3] / "scripts" / "setup_product_supervisor_windows.py"
SPEC = importlib.util.spec_from_file_location("farast_supervisor_setup", SCRIPT_PATH)
assert SPEC is not None and SPEC.loader is not None
SETUP = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(SETUP)


class ProductSupervisorSetupReadinessTests(unittest.TestCase):
    def test_reachable_broker_without_provider_capacity_is_not_ai_ready(self):
        result = SETUP.ai_capability_readiness({
            "configured": True,
            "account_count": 0,
            "ready_for_text": True,
            "ready_for_file_text": False,
            "ready_for_vision": False,
            "ready_for_audio": False,
        })

        self.assertEqual(result, {"file_text": False, "vision": False, "audio": False})
        self.assertFalse(result["file_text"] and result["vision"])

    def test_file_text_and_vision_are_required_and_audio_is_reported_separately(self):
        result = SETUP.ai_capability_readiness({
            "configured": True,
            "account_count": 2,
            "ready_for_text": True,
            "ready_for_file_text": True,
            "ready_for_vision": True,
            "ready_for_audio": False,
        })

        self.assertTrue(result["file_text"] and result["vision"])
        self.assertFalse(result["audio"])

    def test_missing_vision_prevents_full_file_ai_readiness(self):
        result = SETUP.ai_capability_readiness({
            "configured": True,
            "account_count": 1,
            "ready_for_text": True,
            "ready_for_file_text": True,
            "ready_for_vision": False,
            "ready_for_audio": True,
        })

        self.assertFalse(result["file_text"] and result["vision"])


if __name__ == "__main__":
    unittest.main()
