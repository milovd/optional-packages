"""Manifest contract of every package, and the version bump check (tests/version_bumps.py)."""

import json
import re
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "tests"))

import version_bumps  # noqa: E402

MANIFESTS = sorted([*ROOT.glob("modules/**/module.json"), *ROOT.glob("extensions/**/extension.json")])
REQUIRED = ("id", "name", "version", "description", "author", "agovena", "provider")
# The Core release these packages are released for, and the Core release before it.
CORE_RELEASE = "0.1.0"
PREVIOUS_CORE = "0.0.4"


def accepts(constraint: str, version: str) -> bool:
    """Whether a manifest's `agovena` range (comparators, `||` alternatives) accepts a Core version."""

    def parse(text: str) -> tuple[int, ...]:
        return tuple(int(part) for part in text.lstrip("v").split("."))

    if constraint.strip() in ("", "*"):
        return True
    core = parse(version)
    checks = {">=": lambda a, b: a >= b, "<=": lambda a, b: a <= b, ">": lambda a, b: a > b, "<": lambda a, b: a < b, "=": lambda a, b: a == b}
    for alternative in constraint.split("||"):
        terms = re.findall(r"(>=|<=|>|<|=)?\s*(v?\d+\.\d+\.\d+)", alternative)
        if terms and all(checks[op or "="](core, parse(ver)) for op, ver in terms):
            return True
    return False


class ManifestTest(unittest.TestCase):
    def test_every_package_has_a_manifest(self) -> None:
        self.assertGreaterEqual(len(MANIFESTS), 20)

    def test_manifests_are_valid_and_complete(self) -> None:
        for path in MANIFESTS:
            rel = path.relative_to(ROOT).as_posix()
            with self.subTest(manifest=rel):
                data = json.loads(path.read_text(encoding="utf-8"))
                for key in REQUIRED:
                    self.assertIsInstance(data.get(key), str, f"{rel}: '{key}' missing or not a string")
                    self.assertTrue(data[key].strip(), f"{rel}: '{key}' is empty")
                self.assertRegex(data["id"], r"^[a-z0-9]+(-[a-z0-9]+)*$")
                self.assertRegex(data["version"], r"^\d+\.\d+\.\d+$")
                self.assertRegex(data["provider"], r"^Agovena\\(Modules|Extensions)\\[A-Za-z0-9\\]+$")
                self.assertIsInstance(data.get("dependencies", []), list)

    def test_core_constraint_survives_core_patch_releases(self) -> None:
        # Core reads ^0.0.N as >=0.0.N <0.1.0 from 0.0.3 on, but older Cores read it as <0.0.(N+1).
        for path in MANIFESTS:
            with self.subTest(manifest=path.relative_to(ROOT).as_posix()):
                constraint = json.loads(path.read_text(encoding="utf-8"))["agovena"]
                self.assertNotRegex(constraint, r"\^0\.0\.")

    def test_every_package_runs_on_the_core_releases_it_ships_for(self) -> None:
        # A packages release is published before the Core release it belongs to, so stores on the
        # previous Core get it first (PREVIOUS_CORE), and the new Core must accept it (CORE_RELEASE).
        for path in MANIFESTS:
            constraint = json.loads(path.read_text(encoding="utf-8"))["agovena"]
            for core in (PREVIOUS_CORE, CORE_RELEASE):
                with self.subTest(manifest=path.relative_to(ROOT).as_posix(), core=core):
                    self.assertTrue(accepts(constraint, core), f"'{constraint}' does not accept Core {core}")

    def test_constraint_reader(self) -> None:
        self.assertTrue(accepts(">=0.0.1 <0.2.0", "0.1.0"))
        self.assertFalse(accepts(">=0.0.1 <0.1.0", "0.1.0"))
        self.assertTrue(accepts(">=0.0.4, <0.2.0", "0.0.4"))
        self.assertFalse(accepts(">=0.1.0 <0.2.0", "0.0.4"))
        self.assertTrue(accepts(">=0.2.0 || >=0.0.1 <0.1.0", "0.0.9"))
        self.assertTrue(accepts("*", "0.1.0"))

    def test_ids_are_unique_and_kind_matches_folder(self) -> None:
        seen = {}
        for path in MANIFESTS:
            data = json.loads(path.read_text(encoding="utf-8"))
            self.assertNotIn(data["id"], seen, f"duplicate id {data['id']}: {path} and {seen.get(data['id'])}")
            seen[data["id"]] = path
            top = path.relative_to(ROOT).parts[0]
            self.assertEqual(top, "modules" if path.name == "module.json" else "extensions")

    def test_dependencies_name_existing_packages(self) -> None:
        ids = {json.loads(p.read_text(encoding="utf-8"))["id"] for p in MANIFESTS}
        for path in MANIFESTS:
            for dependency in json.loads(path.read_text(encoding="utf-8")).get("dependencies", []):
                name = dependency if isinstance(dependency, str) else dependency.get("id")
                self.assertIn(name, ids, f"{path.relative_to(ROOT)} depends on unknown package {name!r}")


class ConnectionTargetTest(unittest.TestCase):
    """`connection_target` marks settings that decide where stored credentials go, or how safely.

    Core asks for the password and every stored secret again when such a setting changes.
    """

    TARGET_KEYS = {"api_url", "panel_url", "verify_tls"}

    def test_provisioning_endpoint_and_tls_settings_are_connection_targets(self) -> None:
        manifests = sorted(ROOT.glob("extensions/provisioning/*/extension.json"))
        self.assertGreaterEqual(len(manifests), 9)
        for path in manifests:
            with self.subTest(manifest=path.relative_to(ROOT).as_posix()):
                settings = json.loads(path.read_text(encoding="utf-8")).get("settings", [])
                targets = {s["key"] for s in settings if s.get("connection_target") is True}
                self.assertEqual(targets, {s["key"] for s in settings if s["key"] in self.TARGET_KEYS})
                self.assertTrue(targets & {"api_url", "panel_url"})

    def test_connection_target_is_a_boolean_on_provisioning_extensions_only(self) -> None:
        for path in MANIFESTS:
            rel = path.relative_to(ROOT).as_posix()
            for setting in json.loads(path.read_text(encoding="utf-8")).get("settings", []):
                if "connection_target" not in setting:
                    continue
                with self.subTest(manifest=rel, setting=setting["key"]):
                    self.assertIs(setting["connection_target"], True)
                    self.assertTrue(rel.startswith("extensions/provisioning/"))


class VersionBumpTest(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = tempfile.TemporaryDirectory()
        self.repo = Path(self.tmp.name)
        self.git("init", "-q", "-b", "main")
        self.write("modules/demo/module.json", json.dumps({"id": "demo", "version": "1.0.0"}))
        self.write("modules/demo/src/Demo.php", "<?php\n")
        self.write("extensions/payments/pay/extension.json", json.dumps({"id": "pay", "version": "2.0.0"}))
        self.commit("release")
        self.git("tag", "base")

    def tearDown(self) -> None:
        self.tmp.cleanup()

    def git(self, *args: str) -> None:
        subprocess.run(["git", "-c", "user.name=t", "-c", "user.email=t@example.test", *args],
                       cwd=self.repo, check=True, capture_output=True)

    def write(self, rel: str, text: str) -> None:
        path = self.repo / rel
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(text, encoding="utf-8")

    def commit(self, message: str) -> None:
        self.git("add", "-A")
        self.git("commit", "-q", "-m", message)

    def test_unchanged_packages_pass(self) -> None:
        self.write("README.md", "docs only\n")
        self.commit("docs")
        self.assertEqual(version_bumps.check("base", self.repo), [])

    def test_changed_package_without_bump_fails(self) -> None:
        self.write("modules/demo/src/Demo.php", "<?php // changed\n")
        self.commit("change")
        problems = version_bumps.check("base", self.repo)
        self.assertEqual(len(problems), 1)
        self.assertIn("modules/demo", problems[0])

    def test_changed_package_with_bump_passes(self) -> None:
        self.write("modules/demo/src/Demo.php", "<?php // changed\n")
        self.write("modules/demo/module.json", json.dumps({"id": "demo", "version": "1.0.1"}))
        self.commit("change and bump")
        self.assertEqual(version_bumps.check("base", self.repo), [])

    def test_lower_version_fails(self) -> None:
        self.write("extensions/payments/pay/extension.json", json.dumps({"id": "pay", "version": "1.9.9"}))
        self.commit("downgrade")
        self.assertIn("extensions/payments/pay", version_bumps.check("base", self.repo)[0])

    def test_new_package_passes(self) -> None:
        self.write("modules/fresh/module.json", json.dumps({"id": "fresh", "version": "1.0.0"}))
        self.commit("new")
        self.assertEqual(version_bumps.check("base", self.repo), [])


if __name__ == "__main__":
    unittest.main()
