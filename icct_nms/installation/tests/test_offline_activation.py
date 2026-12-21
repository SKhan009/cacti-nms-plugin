"""Isolated tests for the activation planner; never run a package manager."""
import importlib.util
from pathlib import Path
import sys
import types
import unittest
from unittest.mock import Mock, patch

CLI = Path(__file__).resolve().parents[1] / "cli"
sys.path.insert(0, str(CLI))
setup = types.ModuleType("setup")
setup.WORKER_SCRIPTS = {}
setup.verify_package_headers = Mock()
with patch.dict(sys.modules, {"setup": setup}):
    spec = importlib.util.spec_from_file_location("activation_test", CLI / "activation.py")
    activation = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(activation)


class ActivationTests(unittest.TestCase):
    def setUp(self):
        self.runner = Mock()
        self.runner.verified_media.side_effect = lambda media, target, profile: [profile + ".rpm"]
        self.media = Path("/offline")
        self.grouped = {"base": ["snmp", "chrony"], "ntp": ["chrony"], "transfer": ["lftp"]}
        setup.verify_package_headers.reset_mock()

    def test_exact_target_forwarded_for_each_release(self):
        for version in ("8.1", "9.4", "9.8"):
            self.runner.reset_mock()
            target = {"family": "rhel", "id": "rhel", "version": version, "arch": "x86_64"}
            plan = activation.plan_packages(self.runner, self.media, target, self.grouped, {"snmp"}, {})
            self.assertEqual([item[:2] for item in plan], [("base", ["chrony"]), ("transfer", ["lftp"])])
            self.runner.verified_media.assert_any_call(self.media, target, "base")
            self.runner.verified_media.assert_any_call(self.media, target, "transfer")

    def test_no_media_needed_when_all_requirements_present(self):
        self.assertEqual(activation.plan_packages(self.runner, None, {}, self.grouped,
                                                 {"snmp", "chrony", "lftp"}, {}), [])
        self.runner.verified_media.assert_not_called()

    def test_missing_media_fails_closed(self):
        with self.assertRaisesRegex(ValueError, "Matching offline media"):
            activation.plan_packages(self.runner, None, {}, self.grouped, {}, {})

    def test_invalid_second_bundle_aborts_planning(self):
        self.runner.verified_media.side_effect = [["base.rpm"], ValueError("wrong release")]
        with self.assertRaisesRegex(ValueError, "wrong release"):
            activation.plan_packages(self.runner, self.media, {}, self.grouped, {}, {})

    def test_verified_external_installation_is_not_reinstalled(self):
        plan = activation.plan_packages(self.runner, self.media, {}, self.grouped,
                                        {"snmp", "chrony"}, {"lftp": "external"})
        self.assertEqual(plan, [])


if __name__ == "__main__":
    unittest.main()
