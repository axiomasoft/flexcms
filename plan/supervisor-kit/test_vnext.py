#!/usr/bin/env python3
"""Unit and integration tests for the FlexCMS vNext 12-phase supervisor kit."""
from __future__ import annotations

import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

KIT_DIR = Path(__file__).resolve().parent
if str(KIT_DIR) not in sys.path:
    sys.path.insert(0, str(KIT_DIR))

import vnext  # noqa: E402
import vnext_agents  # noqa: E402
import vnext_runner  # noqa: E402


def make_handoff(
    state: Path,
    phase_id: str,
    base_sha: str,
    candidate_sha: str,
    ops: dict,
    attempt: int = 1,
    overrides: dict | None = None,
) -> Path:
    data: dict = {
        "phase": phase_id,
        "BASE_SHA": base_sha,
        "CANDIDATE_SHA": candidate_sha,
        "qaExitCode": 0,
        "pgExitCode": 0,
        "vendorVerifyExitCode": 0,
        "deferred": [],
        "checks": {k: f"ok {k}" for k in vnext.KEYS},
        "nextPhaseNotes": f"Completed {phase_id} cleanly",
    }
    for field, rule in ops["phases"][phase_id].get("extraHandoffChecks", {}).items():
        data[field] = rule["value"]
    if overrides:
        data.update(overrides)
    path = state / phase_id / f"attempt-{attempt}" / "handoff.json"
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps(data, indent=2), encoding="utf-8")
    return path


class VNextSpecsTest(unittest.TestCase):
    def test_specs_and_briefs_are_consistent_and_compact(self) -> None:
        seams, ops = vnext.load_specs()
        self.assertEqual(len(ops["executionOrder"]), 12)
        self.assertEqual(ops["executionOrder"], seams["executionOrder"])
        self.assertTrue(ops["serial"])
        self.assertEqual(ops["defaultEngine"], "agy")
        phases = {p["id"]: p for p in seams["phases"]}
        for pid in ops["executionOrder"]:
            self.assertEqual(ops["phases"][pid]["writeSet"], phases[pid]["writeSet"])
            self.assertEqual(ops["phases"][pid]["dependsOn"], phases[pid]["dependsOn"])
            ex = ops["phases"][pid]["executor"]
            self.assertEqual(ex["engine"], "agy")
            self.assertEqual(ex["model"], "gemini-pro-orchestrator-neon")
            self.assertEqual(ex["orchestrator"]["planner"], "Gemini Neon (High)")
            self.assertIn(ex["orchestrator"]["executor"], ("Gemini Helium (High)", "Gemini Helium (Medium)"))
            brief = vnext.render_brief(pid, ops)
            self.assertLessEqual(len(brief.encode("utf-8")), vnext.MAX_BRIEF_BYTES)
            prompt = vnext.build_prompt(pid, "executor", ops)
            self.assertIn("vnext-run-qa.sh", prompt)
            self.assertIn(pid, prompt)
            for forbidden in (r"\borchestrator\b", r"\bhelium\b", r"(?<!\.)\bneon\b", r"\bоркестратор"):
                self.assertIsNone(re.search(forbidden, prompt, re.IGNORECASE))
        vnext.verify_or_render(render=False)

    def test_writeset_glob_matching(self) -> None:
        ws = ["core/**", "composer.json", "packages/media/*"]
        self.assertTrue(vnext.match_writeset("core/operations/src/Foo.php", ws))
        self.assertTrue(vnext.match_writeset("core", ws))
        self.assertTrue(vnext.match_writeset("composer.json", ws))
        self.assertTrue(vnext.match_writeset("packages/media/composer.json", ws))
        self.assertFalse(vnext.match_writeset("packages/media/src/Foo.php", ws))
        self.assertFalse(vnext.match_writeset("extra/vendors/packman/src/A.php", ws))


class VNextStateMachineTest(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.state = vnext.init_state(Path(self.tmp.name) / "vnext")
        _, self.ops = vnext.load_specs()
        self.tick = 100

    def rec(self, ev: dict) -> dict:
        self.tick += 1
        ev = dict(ev, at=self.tick)
        return vnext.record_event(self.state, ev, self.ops)

    def test_sequential_enforcement_and_full_12_phase_cycle(self) -> None:
        # Cannot start P02 before P01
        with self.assertRaises(ValueError):
            self.rec({"kind": "start", "phase": "P02", "base": "a" * 40})

        sha_idx = 1
        for pid in self.ops["executionOrder"]:
            base = f"{sha_idx:040x}"
            cand = f"{sha_idx + 1:040x}"
            sha_idx += 2
            self.rec({"kind": "start", "phase": pid, "base": base})
            # Cannot start another phase while one is active
            if pid != "P12":
                nxt = self.ops["phases"][pid]["feeds"]
                with self.assertRaises(ValueError):
                    self.rec({"kind": "start", "phase": nxt, "base": base})
            # Cannot finish without gate_pass
            with self.assertRaises(ValueError):
                self.rec({"kind": "finish", "phase": pid, "integration": cand})
            self.rec(
                {
                    "kind": "gate_pass",
                    "phase": pid,
                    "candidate": cand,
                    "handoff": f"{pid}/attempt-1/handoff.json",
                    "handoffSha256": "f" * 64,
                    "nextPhaseNotes": f"note-{pid}",
                }
            )
            self.rec({"kind": "finish", "phase": pid, "integration": cand})

        rep = self.rec({"kind": "complete"})
        self.assertTrue(rep["complete"])
        self.assertEqual(rep["finishedCount"], 12)
        self.assertIsNone(rep["nextPhase"])

    def test_retry_pause_diagnose_resume_flow(self) -> None:
        base = "a" * 40
        cand1 = "b" * 40
        cand2 = "c" * 40
        self.rec({"kind": "start", "phase": "P01", "base": base})
        self.rec({"kind": "gate_fail", "phase": "P01", "candidate": cand1, "errors": ["err1"]})
        self.rec({"kind": "repair", "phase": "P01"})
        q = vnext.replay_state(self.state, self.ops)
        self.assertEqual(q.rows["P01"]["attempt"], 2)
        self.rec({"kind": "gate_fail", "phase": "P01", "candidate": cand1, "errors": ["err2"]})
        self.rec({"kind": "diagnose", "phase": "P01", "summary": "root cause"})
        self.rec({"kind": "pause", "phase": "P01", "reason": "max attempts"})
        self.assertTrue(any("PAUSED" in a for a in vnext.replay_state(self.state, self.ops).report()["alerts"]))
        self.rec({"kind": "resume", "phase": "P01"})
        self.rec({"kind": "gate_pass", "phase": "P01", "candidate": cand2, "handoff": "h.json", "handoffSha256": "0" * 64})
        rep = self.rec({"kind": "finish", "phase": "P01", "integration": cand2})
        self.assertEqual(rep["nextPhase"], "P02")


class VNextHandoffAndGateTest(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name)
        self.state = vnext.init_state(self.root / "state")
        _, self.ops = vnext.load_specs()

    def test_handoff_validation_rules(self) -> None:
        base, cand = "1" * 40, "2" * 40
        good = make_handoff(self.state, "P01", base, cand, self.ops)
        errs, digest, notes = vnext.validate_handoff(good, self.state, "P01", base, cand, self.ops)
        self.assertEqual(errs, [])
        self.assertEqual(len(digest or ""), 64)
        self.assertEqual(notes, "Completed P01 cleanly")

        # Bool must not pass as integer 0 for exit codes
        bad = make_handoff(self.state, "P01", base, cand, self.ops, attempt=2, overrides={"qaExitCode": False})
        errs, _, _ = vnext.validate_handoff(bad, self.state, "P01", base, cand, self.ops)
        self.assertTrue(any("qaExitCode" in e for e in errs))

        # Wrong extraHandoffChecks value fails
        bad2 = make_handoff(self.state, "P01", base, cand, self.ops, attempt=3, overrides={"corePackageCount": 15})
        errs, _, _ = vnext.validate_handoff(bad2, self.state, "P01", base, cand, self.ops)
        self.assertTrue(any("corePackageCount" in e for e in errs))

        # Non-empty deferred fails
        bad3 = make_handoff(self.state, "P01", base, cand, self.ops, attempt=4, overrides={"deferred": ["P02"]})
        errs, _, _ = vnext.validate_handoff(bad3, self.state, "P01", base, cand, self.ops)
        self.assertTrue(any("deferred" in e for e in errs))

        # Outside state dir fails
        outside = self.root / "handoff.json"
        outside.write_text(good.read_text(encoding="utf-8"), encoding="utf-8")
        errs, _, _ = vnext.validate_handoff(outside, self.state, "P01", base, cand, self.ops)
        self.assertTrue(any("inside state dir" in e for e in errs))

    def test_gate_enforces_writeset_and_vendor_readonly(self) -> None:
        repo = self.root / "repo"
        repo.mkdir()
        subprocess.run(["git", "init", "-b", "main"], cwd=repo, check=True, capture_output=True)
        subprocess.run(["git", "config", "user.email", "test@example.com"], cwd=repo, check=True)
        subprocess.run(["git", "config", "user.name", "Test"], cwd=repo, check=True)
        (repo / "composer.json").write_text("{}\n", encoding="utf-8")
        (repo / "extra/vendors/commerz").mkdir(parents=True)
        (repo / "extra/vendors/commerz/a.php").write_text("<?php\n", encoding="utf-8")
        (repo / "extra/vendors/packman").mkdir(parents=True)
        (repo / "extra/vendors/packman/b.php").write_text("<?php\n", encoding="utf-8")
        subprocess.run(["git", "add", "."], cwd=repo, check=True)
        subprocess.run(["git", "commit", "-m", "init"], cwd=repo, check=True, capture_output=True)
        base = vnext.git_out(repo, "rev-parse", "HEAD")

        # Valid change inside P01 writeSet
        (repo / "composer.json").write_text('{"name":"test"}\n', encoding="utf-8")
        subprocess.run(["git", "add", "."], cwd=repo, check=True)
        subprocess.run(["git", "commit", "-m", "feat(vnext/P01): test"], cwd=repo, check=True, capture_output=True)
        cand = vnext.git_out(repo, "rev-parse", "HEAD")
        h = make_handoff(self.state, "P01", base, cand, self.ops)
        res = vnext.run_gate(self.state, "P01", repo, self.ops, base_override=base, handoff_override=h, run_acceptance=False)
        self.assertTrue(res["passed"], res["errors"])

        # Out-of-scope & read-only vendor violation on P02
        (repo / "extra/vendors/packman/b.php").write_text("<?php // mutated\n", encoding="utf-8")
        subprocess.run(["git", "add", "."], cwd=repo, check=True)
        subprocess.run(["git", "commit", "-m", "bad vendor edit"], cwd=repo, check=True, capture_output=True)
        cand2 = vnext.git_out(repo, "rev-parse", "HEAD")
        h2 = make_handoff(self.state, "P02", cand, cand2, self.ops)
        res2 = vnext.run_gate(self.state, "P02", repo, self.ops, base_override=cand, handoff_override=h2, run_acceptance=False)
        self.assertFalse(res2["passed"])
        self.assertTrue(any("Read-only violation" in e for e in res2["errors"]))

    def test_agent_commands_and_runner_dry_run(self) -> None:
        cmd_codex = vnext_agents.build_cli_command("codex", "gpt-6.3-astra", "high", "executor", "msg", Path("/tmp/out"))
        self.assertIn("codex", cmd_codex)
        self.assertIn("danger-full-access", cmd_codex)
        cmd_codex_ro = vnext_agents.build_cli_command("codex", "gpt-6.3-astra", "medium", "diagnose", "msg", Path("/tmp/out"))
        self.assertIn("read-only", cmd_codex_ro)

        orch = {"planner": "Gemini Neon (High)", "executor": "Gemini Helium (High)"}
        cmd_agy = vnext_agents.build_cli_command(
            "agy", "gemini-pro-orchestrator-neon", "high", "executor", "msg", Path("/tmp/out"), orchestrator=orch
        )
        self.assertIn("auto", cmd_agy)
        self.assertIn("--dangerously-skip-permissions", cmd_agy)
        self.assertIn("--settings", cmd_agy)
        settings_arg = cmd_agy[cmd_agy.index("--settings") + 1]
        self.assertEqual(json.loads(settings_arg), {"orchestrator": orch})

        cmd_agy_ro = vnext_agents.build_cli_command("agy", "gemini-4-neon-high", "high", "review", "msg", Path("/tmp/out"))
        self.assertIn("plan", cmd_agy_ro)
        self.assertNotIn("--dangerously-skip-permissions", cmd_agy_ro)
        self.assertNotIn("--settings", cmd_agy_ro)

        # Verify message includes previous phase notes and contains zero orchestrator/model hints
        msg = vnext_agents.build_agent_message(
            "P02", "executor", self.ops, "a" * 40, self.state / "P02/attempt-1/handoff.json", prev_notes="P01 moved 5 vendors"
        )
        self.assertIn("P01 moved 5 vendors", msg)
        for forbidden in (r"\borchestrator\b", r"\bhelium\b", r"(?<!\.)\bneon\b", r"\bоркестратор"):
            self.assertIsNone(re.search(forbidden, msg, re.IGNORECASE))

        rc = vnext_runner.run_phase_sequence(
            repo=vnext.REPO_ROOT,
            state=self.state,
            ops=self.ops,
            start_phase="P01",
            end_phase="P12",
            dry_run=True,
        )
        self.assertEqual(rc, 0)

    def test_runner_mocked_two_phase_sequential_merge(self) -> None:
        repo = self.root / "mini-repo"
        repo.mkdir()
        subprocess.run(["git", "init", "-b", "main"], cwd=repo, check=True, capture_output=True)
        subprocess.run(["git", "config", "user.email", "test@example.com"], cwd=repo, check=True)
        subprocess.run(["git", "config", "user.name", "Test"], cwd=repo, check=True)
        (repo / "composer.json").write_text("{}\n", encoding="utf-8")
        subprocess.run(["git", "add", "."], cwd=repo, check=True)
        subprocess.run(["git", "commit", "-m", "seed"], cwd=repo, check=True, capture_output=True)

        mini_ops = json.loads(json.dumps(self.ops))
        mini_ops["composeFile"] = "nonexistent-compose.yml"
        mini_ops["worktreeRoot"] = str(self.root / "wts")
        mini_ops["executionOrder"] = ["P01", "P02"]
        mini_ops["phases"]["P01"]["acceptanceCommands"] = ["test -f composer.json"]
        mini_ops["phases"]["P02"]["acceptanceCommands"] = ["test -f artisan"]

        def fake_launch(
            state,
            tree,
            phase_id,
            role,
            engine,
            model,
            effort,
            message,
            timeout_seconds=3600,
            sandbox=None,
            orchestrator=None,
        ):
            base = vnext.git_out(tree, "rev-parse", "HEAD")
            if phase_id == "P01":
                (tree / "composer.json").write_text('{"p":1}\n', encoding="utf-8")
            else:
                (tree / "artisan").write_text("#!/usr/bin/env php\n", encoding="utf-8")
            subprocess.run(["git", "add", "."], cwd=tree, check=True)
            subprocess.run(["git", "commit", "-m", f"feat(vnext/{phase_id}): mock"], cwd=tree, check=True, capture_output=True)
            cand = vnext.git_out(tree, "rev-parse", "HEAD")
            make_handoff(state, phase_id, base, cand, mini_ops)
            run_dir = state / "runs" / f"{phase_id}-mock"
            run_dir.mkdir(parents=True, exist_ok=True)
            return 0, run_dir

        real_run_gate = vnext.run_gate

        def fake_run_gate(state, phase_id, tree, ops, base_override=None, handoff_override=None, run_acceptance=False):
            return real_run_gate(state, phase_id, tree, ops, base_override, handoff_override, run_acceptance=False)

        with (
            patch("vnext.brief_digest", return_value="0" * 64),
            patch("vnext_agents.launch", side_effect=fake_launch),
            patch("vnext.run_gate", side_effect=fake_run_gate),
        ):
            rc = vnext_runner.run_phase_sequence(
                repo=repo,
                state=self.state,
                ops=mini_ops,
                start_phase="P01",
                end_phase="P02",
                dry_run=False,
            )
        self.assertEqual(rc, 0)
        q = vnext.replay_state(self.state, mini_ops)
        self.assertEqual(q.finished, ["P01", "P02"])
        self.assertTrue(q.complete)


if __name__ == "__main__":
    unittest.main(verbosity=2)
