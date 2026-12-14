#!/usr/bin/env python3
"""Release gate for the Release workflow of the optional packages.

Refuses to publish a release for a tag unless every run of the CI workflow for exactly the tagged
commit finished green, with every job of the latest attempt concluded ``success``. Job names are not
hard-coded, so new jobs are checked whatever they are called. Same rule as the Agovena Core release.

A run that is still queued or in progress is waited for (``--wait-minutes``). A commit without any
CI run gets a short grace period (``--grace-minutes``) in case the branch push that starts CI raced
with the tag push. Runs that were cancelled are ignored as long as at least one other run for the
commit completed; every other run must be green, so a red run has to be re-run before releasing.

Exit code 0 means the release may be published, 1 means it is refused. Standard library only.
"""

from __future__ import annotations

import argparse
import json
import os
import re
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from dataclasses import dataclass, field
from typing import Callable, Iterable

API = "https://api.github.com"

PASS = "pass"
PENDING = "pending"
MISSING = "missing"
FAIL = "fail"


# --------------------------------------------------------------------------- CI evaluation


@dataclass
class Verdict:
    status: str
    messages: list[str] = field(default_factory=list)


def _run_label(run: dict) -> str:
    parts = [f"run {run.get('id')}"]
    if run.get("event"):
        parts.append(str(run["event"]))
    if run.get("head_branch"):
        parts.append(f"on {run['head_branch']}")
    if run.get("run_attempt"):
        parts.append(f"attempt {run['run_attempt']}")
    label = ", ".join(parts)
    if run.get("html_url"):
        label += f" ({run['html_url']})"
    return label


def evaluate(runs: list[dict], jobs_for: Callable[[int], list[dict]], sha: str, workflow: str) -> Verdict:
    """Decide on the CI runs of one commit. ``jobs_for(run_id)`` returns the jobs of the latest attempt."""
    runs = [r for r in runs if r.get("head_sha") in (None, sha)]
    if not runs:
        return Verdict(MISSING, [
            f"No {workflow} run found for commit {sha}. Push the commit to dev, main or a release/** "
            "branch and wait until CI is green before tagging."
        ])

    pending = [r for r in runs if r.get("status") != "completed"]
    if pending:
        return Verdict(PENDING, [f"Waiting for {_run_label(r)}: {r.get('status')}" for r in pending])

    relevant = [r for r in runs if r.get("conclusion") != "cancelled"]
    if not relevant:
        return Verdict(FAIL, [
            f"Every {workflow} run for commit {sha} was cancelled. Re-run CI and release when it is green."
        ])

    problems: list[str] = []
    for run in sorted(relevant, key=lambda r: r.get("id") or 0):
        label = _run_label(run)
        if run.get("conclusion") != "success":
            problems.append(f"{label} concluded {run.get('conclusion')!r}, not 'success'.")
        jobs = jobs_for(int(run["id"]))
        if not jobs:
            problems.append(f"{label} has no jobs.")
        for job in jobs:
            if job.get("status") != "completed" or job.get("conclusion") != "success":
                state = job.get("conclusion") or job.get("status")
                problems.append(f"{label}: job {job.get('name')!r} is {state!r}, not 'success'.")

    if problems:
        return Verdict(FAIL, problems + [
            "Fix or re-run the failing CI jobs for this exact commit, then re-run the Release workflow."
        ])

    job_total = sum(len(jobs_for(int(r["id"]))) for r in relevant)
    return Verdict(PASS, [
        f"{len(relevant)} {workflow} run(s) for commit {sha} are green ({job_total} jobs, all success)."
    ])


# --------------------------------------------------------------------------- GitHub API


class GitHubClient:
    def __init__(self, repo: str, token: str | None, api: str = API) -> None:
        self.repo = repo
        self.token = token
        self.api = api.rstrip("/")
        self._jobs: dict[int, list[dict]] = {}

    def get(self, path: str, params: dict[str, str | int]) -> dict:
        url = f"{self.api}{path}?{urllib.parse.urlencode(params)}"
        headers = {"Accept": "application/vnd.github+json", "X-GitHub-Api-Version": "2022-11-28"}
        if self.token:
            headers["Authorization"] = f"Bearer {self.token}"
        request = urllib.request.Request(url, headers=headers)
        with urllib.request.urlopen(request, timeout=30) as response:
            return json.loads(response.read().decode("utf-8"))

    def paginate(self, path: str, key: str, params: dict[str, str | int]) -> list[dict]:
        items: list[dict] = []
        page = 1
        while True:
            data = self.get(path, {**params, "per_page": 100, "page": page})
            batch = data.get(key) or []
            items.extend(batch)
            total = data.get("total_count")
            if len(batch) < 100 or (isinstance(total, int) and len(items) >= total):
                return items
            page += 1

    def runs(self, workflow: str, sha: str) -> list[dict]:
        path = f"/repos/{self.repo}/actions/workflows/{urllib.parse.quote(workflow)}/runs"
        return self.paginate(path, "workflow_runs", {"head_sha": sha})

    def jobs(self, run_id: int) -> list[dict]:
        if run_id not in self._jobs:
            path = f"/repos/{self.repo}/actions/runs/{run_id}/jobs"
            self._jobs[run_id] = self.paginate(path, "jobs", {"filter": "latest"})
        return self._jobs[run_id]

    def forget_jobs(self) -> None:
        self._jobs.clear()


def gate_ci(
    client: GitHubClient,
    sha: str,
    workflow: str,
    wait_minutes: float,
    grace_minutes: float,
    poll_seconds: float,
    sleep: Callable[[float], None] = time.sleep,
    clock: Callable[[], float] = time.monotonic,
    out: Callable[[str], None] = print,
) -> Verdict:
    start = clock()
    while True:
        client.forget_jobs()
        verdict = evaluate(client.runs(workflow, sha), client.jobs, sha, workflow)
        elapsed = (clock() - start) / 60
        limit = grace_minutes if verdict.status == MISSING else wait_minutes
        if verdict.status in (PASS, FAIL):
            return verdict
        if elapsed >= limit:
            reason = "no CI run appeared" if verdict.status == MISSING else "CI did not finish"
            return Verdict(FAIL, verdict.messages + [
                f"Gave up after {elapsed:.0f} minute(s): {reason}. Re-run the Release workflow when CI is green."
            ])
        for message in verdict.messages:
            out(message)
        sleep(poll_seconds)


# --------------------------------------------------------------------------- CLI


def _emit(messages: Iterable[str], error: bool) -> None:
    for message in messages:
        if error:
            print(f"::error title=Release gate::{message}", file=sys.stderr)
        else:
            print(message)


def main(argv: list[str] | None = None, client_factory: Callable[[str, str | None], GitHubClient] = GitHubClient) -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    sub = parser.add_subparsers(dest="command", required=True)

    ci = sub.add_parser("ci", help="Every CI run for the commit must be green")
    ci.add_argument("--repo", required=True, help="owner/name")
    ci.add_argument("--sha", required=True)
    ci.add_argument("--workflow", default="ci.yml")
    ci.add_argument("--wait-minutes", type=float, default=90)
    ci.add_argument("--grace-minutes", type=float, default=5)
    ci.add_argument("--poll-seconds", type=float, default=60)

    args = parser.parse_args(argv)

    if not re.fullmatch(r"[0-9a-f]{40}", args.sha):
        _emit([f"--sha must be a full 40 character commit SHA, got {args.sha!r}."], error=True)
        return 1
    client = client_factory(args.repo, os.environ.get("GITHUB_TOKEN") or os.environ.get("GH_TOKEN"))
    try:
        verdict = gate_ci(client, args.sha, args.workflow, args.wait_minutes, args.grace_minutes, args.poll_seconds)
    except urllib.error.HTTPError as exc:
        _emit([f"GitHub API request failed: HTTP {exc.code} {exc.reason}. The token needs actions: read."], error=True)
        return 1
    except urllib.error.URLError as exc:
        _emit([f"GitHub API request failed: {exc.reason}."], error=True)
        return 1
    if verdict.status != PASS:
        _emit(verdict.messages, error=True)
        return 1
    _emit(verdict.messages, error=False)
    return 0


if __name__ == "__main__":
    sys.exit(main())
