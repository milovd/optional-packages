"""Tests for .github/scripts/release_gate.py and its use in .github/workflows/release.yml.

Run: python3 -m unittest discover -s tests
"""

from __future__ import annotations

import contextlib
import io
import re
import sys
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / ".github" / "scripts"))

import release_gate as gate  # noqa: E402

SHA = "3652cbd14bd4e6de2a9ec405fdf19810290562d7"
OTHER_SHA = "8f4e73e0000000000000000000000000000000aa"
REPO = "milovd/optional-packages"
RUNS_PATH = f"/repos/{REPO}/actions/workflows/ci.yml/runs"


def jobs_path(run_id: int) -> str:
    return f"/repos/{REPO}/actions/runs/{run_id}/jobs"


def run(run_id: int, status: str = "completed", conclusion: str | None = "success", **extra) -> dict:
    return {"id": run_id, "head_sha": SHA, "status": status, "conclusion": conclusion, "event": "push",
            "head_branch": extra.pop("branch", "main"), "run_attempt": 1,
            "html_url": f"https://github.com/{REPO}/actions/runs/{run_id}", **extra}


def job(name: str = "packages", conclusion: str | None = "success", status: str = "completed") -> dict:
    return {"name": name, "status": status, "conclusion": conclusion}


class FakeClient(gate.GitHubClient):
    """Serves canned API pages; a list of responses per path simulates CI progressing between polls."""

    def __init__(self, responses: dict[str, list[dict]]) -> None:
        super().__init__(REPO, token=None)
        self.responses = responses
        self.calls: list[tuple[str, dict]] = []

    def get(self, path: str, params: dict) -> dict:
        self.calls.append((path, dict(params)))
        queue = self.responses[path]
        return queue.pop(0) if len(queue) > 1 else queue[0]


class EvaluateTest(unittest.TestCase):
    def evaluate(self, runs: list[dict], jobs: dict[int, list[dict]]) -> gate.Verdict:
        return gate.evaluate(runs, lambda run_id: jobs.get(run_id, []), SHA, "ci.yml")

    def test_green_run_passes(self) -> None:
        verdict = self.evaluate([run(1)], {1: [job()]})
        self.assertEqual(verdict.status, gate.PASS, verdict.messages)
        self.assertIn("1 jobs", verdict.messages[0])

    def test_commit_without_ci_run_is_missing(self) -> None:
        verdict = self.evaluate([], {})
        self.assertEqual(verdict.status, gate.MISSING)
        self.assertIn(SHA, verdict.messages[0])

    def test_red_job_is_refused_with_run_url(self) -> None:
        verdict = self.evaluate([run(7, conclusion="failure")], {7: [job(conclusion="failure")]})
        self.assertEqual(verdict.status, gate.FAIL)
        self.assertIn(f"https://github.com/{REPO}/actions/runs/7", verdict.messages[0])
        self.assertTrue(any("'packages' is 'failure'" in m for m in verdict.messages), verdict.messages)

    def test_new_jobs_are_checked_without_knowing_their_names(self) -> None:
        verdict = self.evaluate([run(1)], {1: [job(), job("php (8.4)", "failure")]})
        self.assertEqual(verdict.status, gate.FAIL)
        self.assertTrue(any("'php (8.4)'" in m for m in verdict.messages))

    def test_skipped_job_in_a_successful_run_is_refused(self) -> None:
        self.assertEqual(self.evaluate([run(1)], {1: [job(conclusion="skipped")]}).status, gate.FAIL)

    def test_in_progress_run_is_pending(self) -> None:
        self.assertEqual(self.evaluate([run(1, status="in_progress", conclusion=None)], {}).status, gate.PENDING)

    def test_one_red_run_blocks_even_when_another_run_is_green(self) -> None:
        runs = [run(1, branch="dev"), run(2, branch="main", conclusion="failure")]
        verdict = self.evaluate(runs, {1: [job()], 2: [job(conclusion="failure")]})
        self.assertEqual(verdict.status, gate.FAIL)

    def test_cancelled_runs_are_ignored_next_to_a_green_run(self) -> None:
        runs = [run(1, conclusion="cancelled"), run(2)]
        self.assertEqual(self.evaluate(runs, {1: [job(conclusion="cancelled")], 2: [job()]}).status, gate.PASS)

    def test_only_cancelled_runs_are_refused(self) -> None:
        self.assertEqual(self.evaluate([run(1, conclusion="cancelled")], {}).status, gate.FAIL)

    def test_run_without_jobs_is_refused(self) -> None:
        self.assertEqual(self.evaluate([run(1)], {1: []}).status, gate.FAIL)

    def test_runs_for_other_commits_are_ignored(self) -> None:
        other = run(1)
        other["head_sha"] = OTHER_SHA
        self.assertEqual(self.evaluate([other], {1: [job()]}).status, gate.MISSING)


class GateLoopTest(unittest.TestCase):
    def loop(self, client: FakeClient, wait: float = 90, grace: float = 5) -> tuple[gate.Verdict, list[float]]:
        now = [0.0]
        sleeps: list[float] = []

        def sleep(seconds: float) -> None:
            sleeps.append(seconds)
            now[0] += seconds

        verdict = gate.gate_ci(client, SHA, "ci.yml", wait, grace, 60, sleep=sleep, clock=lambda: now[0], out=lambda _: None)
        return verdict, sleeps

    def test_waits_for_running_ci_then_passes(self) -> None:
        running = {"total_count": 1, "workflow_runs": [run(5, status="in_progress", conclusion=None)]}
        green = {"total_count": 1, "workflow_runs": [run(5)]}
        client = FakeClient({RUNS_PATH: [running, running, green], jobs_path(5): [{"total_count": 1, "jobs": [job()]}]})
        verdict, sleeps = self.loop(client)
        self.assertEqual(verdict.status, gate.PASS, verdict.messages)
        self.assertEqual(sleeps, [60, 60])
        self.assertEqual(client.calls[0][1]["head_sha"], SHA)
        jobs_call = next(params for path, params in client.calls if path.endswith("/jobs"))
        self.assertEqual(jobs_call["filter"], "latest")

    def test_gives_up_when_ci_keeps_running(self) -> None:
        running = {"total_count": 1, "workflow_runs": [run(5, status="queued", conclusion=None)]}
        verdict, sleeps = self.loop(FakeClient({RUNS_PATH: [running]}), wait=3)
        self.assertEqual(verdict.status, gate.FAIL)
        self.assertEqual(len(sleeps), 3)
        self.assertIn("CI did not finish", verdict.messages[-1])

    def test_missing_run_only_gets_the_grace_period(self) -> None:
        verdict, sleeps = self.loop(FakeClient({RUNS_PATH: [{"total_count": 0, "workflow_runs": []}]}), grace=2)
        self.assertEqual(verdict.status, gate.FAIL)
        self.assertEqual(len(sleeps), 2)
        self.assertIn("no CI run appeared", verdict.messages[-1])

    def test_failure_returns_immediately(self) -> None:
        client = FakeClient({RUNS_PATH: [{"total_count": 1, "workflow_runs": [run(5, conclusion="failure")]}],
                             jobs_path(5): [{"total_count": 1, "jobs": [job(conclusion="failure")]}]})
        verdict, sleeps = self.loop(client)
        self.assertEqual(verdict.status, gate.FAIL)
        self.assertEqual(sleeps, [])

    def test_cli_refuses_a_short_sha(self) -> None:
        stderr = io.StringIO()
        with contextlib.redirect_stderr(stderr):
            self.assertEqual(gate.main(["ci", "--repo", REPO, "--sha", SHA[:8]]), 1)
        self.assertIn("40 character", stderr.getvalue())

    def test_cli_exit_codes(self) -> None:
        green = FakeClient({RUNS_PATH: [{"total_count": 1, "workflow_runs": [run(5)]}],
                            jobs_path(5): [{"total_count": 1, "jobs": [job()]}]})
        with contextlib.redirect_stdout(io.StringIO()):
            self.assertEqual(gate.main(["ci", "--repo", REPO, "--sha", SHA], client_factory=lambda r, t: green), 0)

        red = FakeClient({RUNS_PATH: [{"total_count": 1, "workflow_runs": [run(5, conclusion="failure")]}],
                          jobs_path(5): [{"total_count": 1, "jobs": [job(conclusion="failure")]}]})
        stderr = io.StringIO()
        with contextlib.redirect_stderr(stderr):
            self.assertEqual(gate.main(["ci", "--repo", REPO, "--sha", SHA], client_factory=lambda r, t: red), 1)
        self.assertIn("::error title=Release gate::", stderr.getvalue())


class ReleaseWorkflowTest(unittest.TestCase):
    """The workflow must ask the gate before it creates a release, for the commit the tag points at."""

    workflow = (ROOT / ".github" / "workflows" / "release.yml").read_text(encoding="utf-8")

    def test_the_token_may_read_actions(self) -> None:
        self.assertRegex(self.workflow, r"(?m)^permissions:\n(?:  .*\n)*  actions: read$")

    def test_the_gate_runs_for_the_tagged_commit_before_the_release_is_created(self) -> None:
        gate_call = self.workflow.find("python3 .github/scripts/release_gate.py ci")
        create = self.workflow.find("gh release create")
        self.assertGreater(gate_call, 0)
        self.assertGreater(create, gate_call)
        self.assertIn('sha="$(git rev-parse "$tag^{commit}")"', self.workflow)
        self.assertIn('--sha "$sha"', self.workflow)
        self.assertIn("--workflow ci.yml", self.workflow)

    def test_a_refused_tag_is_skipped_and_fails_the_job(self) -> None:
        loop = self.workflow[self.workflow.find("for tag in"):]
        self.assertRegex(loop, r"release_gate\.py ci[^\n]*\n(?:.*\n){0,6}?\s+refused=1\n\s+continue")
        self.assertRegex(loop, r'exit "\$refused"')

    def test_existing_releases_do_not_wait_for_ci(self) -> None:
        loop = self.workflow[self.workflow.find("for tag in"):]
        view = loop.find("gh release view")
        self.assertGreater(loop.find("release_gate.py"), loop.find("continue", view))


if __name__ == "__main__":
    unittest.main()
