#!/usr/bin/env python3
"""Fail when a package changed since a base ref without a higher manifest version.

Installed packages only change when their version changes, so every package whose files differ
between the base (normally the last release, `main` or the previous tag) and HEAD must declare a
higher `version` in its module.json or extension.json than it had at the base.

Usage: python3 tests/version_bumps.py <base-ref>
"""

from __future__ import annotations

import json
import re
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
MANIFESTS = ("module.json", "extension.json")
SEMVER = re.compile(r"^(\d+)\.(\d+)\.(\d+)$")


def git(*args: str, cwd: Path = ROOT) -> str:
    return subprocess.run(["git", *args], cwd=cwd, check=True, capture_output=True, text=True).stdout


def package_dirs(cwd: Path = ROOT) -> list[str]:
    """Package directories (relative, POSIX) at HEAD: every directory holding a manifest."""
    files = git("ls-files", "--", "modules", "extensions", cwd=cwd).splitlines()
    return sorted({f.rsplit("/", 1)[0] for f in files if f.rsplit("/", 1)[-1] in MANIFESTS})


def manifest_version(ref: str | None, directory: str, cwd: Path = ROOT) -> str | None:
    for name in MANIFESTS:
        path = f"{directory}/{name}"
        try:
            text = git("show", f"{ref}:{path}", cwd=cwd) if ref else (cwd / path).read_text(encoding="utf-8")
        except (subprocess.CalledProcessError, FileNotFoundError):
            continue
        return str(json.loads(text).get("version", ""))
    return None


def parse(version: str | None) -> tuple[int, int, int] | None:
    match = SEMVER.match(version or "")
    return tuple(int(p) for p in match.groups()) if match else None  # type: ignore[return-value]


def check(base: str, cwd: Path = ROOT) -> list[str]:
    changed = git("diff", "--name-only", f"{base}...HEAD", "--", "modules", "extensions", cwd=cwd).splitlines()
    problems = []
    for directory in package_dirs(cwd):
        if not any(f.startswith(directory + "/") for f in changed):
            continue
        before, after = manifest_version(base, directory, cwd), manifest_version(None, directory, cwd)
        if before is None:
            print(f"{directory}: new package at {after}")
            continue
        if parse(after) is None:
            problems.append(f"{directory}: version {after!r} is not MAJOR.MINOR.PATCH")
        elif parse(before) is not None and parse(after) <= parse(before):
            problems.append(f"{directory}: files changed since {base} but version stays {after} (was {before}); bump it")
        else:
            print(f"{directory}: {before} -> {after}")
    return problems


def main(argv: list[str]) -> int:
    if len(argv) != 1:
        print(__doc__, file=sys.stderr)
        return 2
    problems = check(argv[0])
    for problem in problems:
        print(f"::error title=Package version::{problem}", file=sys.stderr)
    if not problems:
        print(f"Every package changed since {argv[0]} has a higher version.")
    return 1 if problems else 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
