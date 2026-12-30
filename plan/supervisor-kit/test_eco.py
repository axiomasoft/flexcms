#!/usr/bin/env python3
"""Unit and mocked integration tests for the multi-repo FlexCMS + FlexCRM supervisor (eco)."""
from __future__ import annotations

import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest import mock

KIT_DIR = Path(__file__).resolve().parent
if str(KIT_DIR) not in sys.path:
    sys.path.insert(0, str(KIT_DIR))

import eco  # noqa: E402
import eco_agents  # noqa: E402
import eco_runner  # noqa: E402


def _init_git_repo(path: Path) -> str:
    path.mkdir(parents=True, exist_ok=True)
    subprocess.run(["git", "-C", str(path), "init", "-b", "main"], check=True, capture_output=True)
    subprocess.run(["git", "-C", str(path), "config", "user.email", "test@example.com"], check=True, capture_output=True)
    subprocess.run(["git", "-C", str(path), "config", "user.name", "Test"], check=True, capture_output=True)
    (path / "README.md").write_text("init\n", encoding="utf-8")
    subprocess.run(["git", "-C", str(path), "add", "."], check=True, capture_output=True)
    subprocess.run(["git", "-C", str(path), "commit", "-m", "init"], check=True, capture_output=True)
    return subprocess.run(["git", "-C", str(path), "rev-parse", "HEAD"], check=True, text=True, capture_output=True).stdout.strip()


class EcoSupervisorTest(unittest.TestCase):
    def test_real_w1_sample_and_preflight_tuple_unpack(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            state = Path(tmp) / "eco"
            eco.init_state(state)
            mode, rows = eco_runner.w1.sample(state)
            self.assertIn(mode, ("OK", "SERIAL", "HOLD", "STOP"))
            self.assertIsInstance(rows, dict)

            report = eco.preflight(state)
            self.assertIn(report["diskMode"], ("OK", "SERIAL", "HOLD", "STOP"))
            self.assertTrue(report["qaWrapperExecutable"])

    def test_specs_and_briefs_in_sync(self) -> None:
        changed = eco.verify_or_render(render=False)
        self.assertEqual(changed, [])

    def test_prompt_hygiene_no_meta_leaks_and_absolute_paths(self) -> None:
        _, ops = eco.load_specs()
        for pid in ops["executionOrder"]:
            brief_raw = (eco.BRIEFS_DIR / f"{pid}.md").read_text(encoding="utf-8")
            self.assertIn("$FLEXCMS_ROOT", brief_raw)
            self.assertIn("$QA_WRAPPER", brief_raw)
            self.assertNotIn("/home/", brief_raw)
            prompt = eco_agents.compose_prompt(
                phase_id=pid,
                role="executor",
                base_sha="0" * 40,
                handoff_path=Path("/tmp/handoff.json"),
                ops=ops,
            )
            lower = prompt.lower()
            for banned in eco_agents.FORBIDDEN_PROMPT_TERMS:
                self.assertNotIn(banned, lower, f"{pid} leaked {banned}")
            self.assertIn(f"REPO: {ops['phases'][pid]['repo']}", prompt)
            self.assertIn(str(eco.TARGET_DIR / "phases" / f"{pid}.md"), prompt)
            self.assertIn(str(eco.QA_WRAPPER), prompt)
            self.assertNotIn("$FLEXCMS_ROOT", prompt)
            self.assertNotIn("$QA_WRAPPER", prompt)

    def test_all_phases_have_agy_orchestrator_config(self) -> None:
        _, ops = eco.load_specs()
        expected_orch = {"planner": "Gemini Neon (High)", "executor": "Gemini Helium (High)"}
        for pid in ops["executionOrder"]:
            ex = ops["phases"][pid]["executor"]
            self.assertEqual(ex["engine"], "agy", pid)
            self.assertEqual(ex["model"], "gemini-pro-orchestrator-neon", pid)
            self.assertEqual(ex["orchestrator"], expected_orch, pid)

    def test_agy_orchestrator_cli_command_and_flags(self) -> None:
        orch = {"planner": "Gemini Neon (High)", "executor": "Gemini Helium (High)"}
        cmd_exec = eco_agents.build_cli_command(
            engine="agy",
            model="gemini-pro-orchestrator-neon",
            effort="high",
            role="executor",
            tree=Path("/tmp/wt"),
            prompt_text="hello",
            orchestrator=orch,
            add_dirs=[Path("/tmp/state/P01"), Path("/tmp/plan")],
        )
        self.assertEqual(
            cmd_exec,
            [
                "agy",
                "--model",
                "gemini-pro-orchestrator-neon",
                "--mode",
                "auto",
                "--effort",
                "high",
                "--disable-slash-commands",
                "--dangerously-skip-permissions",
                "--add-dir",
                "/tmp/state/P01",
                "--add-dir",
                "/tmp/plan",
                "--settings",
                '{"orchestrator":{"planner":"Gemini Neon (High)","executor":"Gemini Helium (High)"}}',
                "-p",
                "hello",
            ],
        )

        cmd_review = eco_agents.build_cli_command(
            engine="agy",
            model="gemini-4-neon-high",
            effort="high",
            role="review",
            tree=Path("/tmp/wt"),
            prompt_text="check",
            orchestrator=orch,
            add_dirs=[Path("/tmp/state/P01")],
            json_schema=eco_agents.REVIEW_JSON_SCHEMA,
        )
        self.assertEqual(
            cmd_review,
            [
                "agy",
                "--model",
                "gemini-4-neon-high",
                "--mode",
                "plan",
                "--effort",
                "high",
                "--disable-slash-commands",
                "--sandbox",
                "--dangerously-skip-permissions",
                "--add-dir",
                "/tmp/state/P01",
                "--json-schema",
                eco_agents.REVIEW_JSON_SCHEMA,
                "-p",
                "check",
            ],
        )
        self.assertNotIn("--settings", cmd_review)

    def test_preserve_artifacts_fails_on_missing_or_empty(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            state = root / "state"
            wt = root / "wt"
            wt.mkdir()
            with self.assertRaises(RuntimeError):
                eco_runner.preserve_artifacts(state, "P08", wt, ["build/platform-dist"])
            (wt / "build" / "platform-dist").mkdir(parents=True)
            with self.assertRaises(RuntimeError):
                eco_runner.preserve_artifacts(state, "P08", wt, ["build/platform-dist"])

    def test_depends_on_and_artifact_manifest_verification(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            state = root / "state"
            wt = root / "wt"
            (wt / "build" / "platform-dist").mkdir(parents=True)
            (wt / "build" / "platform-dist" / "manifest.json").write_text('{"ok":true}\n', encoding="utf-8")
            eco_runner.preserve_artifacts(state, "P09", wt, ["build/platform-dist"])
            eco_runner.verify_artifact_manifest(state, "P09")
            # Tamper artifact -> mismatch must raise!
            (state / "artifacts" / "P09" / "build" / "platform-dist" / "manifest.json").write_text('{"ok":false}\n', encoding="utf-8")
            with self.assertRaises(RuntimeError):
                eco_runner.verify_artifact_manifest(state, "P09")

            # Missing dependency done -> run_phase_sequence pauses cleanly!
            crm = root / "flexcrm"
            _init_git_repo(crm)
            ops = {
                "format": "flexcms.eco.operations.v1",
                "repos": {"flexcrm": {"path": str(crm), "integrationBranch": "eco/unification-v1", "worktreeRoot": str(root / "wt2"), "vendorReadOnlyPrefix": ".private-vendor/", "env": {"FLEXCRM_PROFILE": "full"}}},
                "executionOrder": ["P09", "P10"],
                "diagnoseAgent": {"engine": "agy", "model": "gemini-4-neon-high", "effort": "high"},
                "reviewAgent": {"engine": "agy", "model": "gemini-4-neon-high", "effort": "high"},
                "phases": {
                    "P09": {"title": "a", "wave": "W3", "repo": "flexcrm", "readOnlyRepos": [], "dependsOn": [], "after": None, "feeds": "P10", "executor": {"engine": "agy", "model": "gemini-pro-orchestrator-neon", "effort": "high"}, "timeoutSeconds": 60, "commitPrefix": "feat: ", "writeSet": ["a"], "artifacts": ["build/platform-dist"], "qaSuites": ["gate"], "acceptanceCommands": [], "criteria": {k: "ok" for k in eco.KEYS}, "extraHandoffChecks": {"okFlag": {"op": "==", "value": True}}},
                    "P10": {"title": "b", "wave": "W4", "repo": "flexcrm", "readOnlyRepos": [], "dependsOn": ["P09"], "after": "P09", "feeds": None, "executor": {"engine": "agy", "model": "gemini-pro-orchestrator-neon", "effort": "high"}, "timeoutSeconds": 60, "commitPrefix": "feat: ", "writeSet": ["b"], "artifacts": [], "qaSuites": ["gate"], "acceptanceCommands": [], "criteria": {k: "ok" for k in eco.KEYS}, "extraHandoffChecks": {"okFlag": {"op": "==", "value": True}}},
                },
            }
            with (
                mock.patch.object(eco_runner.eco, "verify_or_render", return_value=[]),
                mock.patch.object(eco_runner, "pin_plan_digest", return_value="0" * 64),
                mock.patch.object(eco_runner, "ensure_pipeline_signing_key", return_value=(root / "k", root / "p")),
                mock.patch.object(eco_runner.eco, "REPO_ROOT", root / "fake-plan-root"),
            ):
                rc = eco_runner.run_phase_sequence(state, ops, "P10", "P10")
            self.assertEqual(rc, 1)
            q = eco.EcoQueue.load(state, ops)
            self.assertEqual(q.phases["P10"]["stage"], "paused")
            self.assertIn("Dependency P09 is not done", q.phases["P10"]["lastError"])

    def test_negative_git_grep_under_bash_euo_pipefail(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            repo = Path(tmp) / "repo"
            _init_git_repo(repo)
            ok = eco._run_acceptance_cmd(
                "neg-ok",
                "! git grep -n 'NONEXISTENT_TOKEN_XYZ' -- README.md",
                repo,
                timeout_seconds=15,
                shell=True,
            )
            self.assertIsNone(ok)
            fail = eco._run_acceptance_cmd(
                "neg-fail",
                "! git grep -n 'init' -- README.md",
                repo,
                timeout_seconds=15,
                shell=True,
            )
            self.assertIsNotNone(fail)

    def test_flexcrm_env_profile_merged_in_acceptance(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            state = root / "state"
            state.mkdir()
            repo = root / "crm"
            base = _init_git_repo(repo)
            (repo / "x.txt").write_text("1\n", encoding="utf-8")
            subprocess.run(["git", "-C", str(repo), "add", "x.txt"], check=True, capture_output=True)
            subprocess.run(["git", "-C", str(repo), "commit", "-m", "chg"], check=True, capture_output=True)
            cand = subprocess.run(["git", "-C", str(repo), "rev-parse", "HEAD"], check=True, text=True, capture_output=True).stdout.strip()
            hf = state / "hf.json"
            hf.write_text(
                json.dumps({
                    "phase": "P10", "repo": "flexcrm", "BASE_SHA": base, "CANDIDATE_SHA": cand,
                    "gateExitCode": 0, "deferred": [], "checks": {k: "ok" for k in eco.KEYS}, "okFlag": True,
                }),
                encoding="utf-8",
            )
            ops = {
                "qaTimeoutSeconds": 30,
                "repos": {"flexcrm": {"vendorReadOnlyPrefix": ".private-vendor/", "env": {"FLEXCRM_PROFILE": "full"}}},
                "phases": {"P10": {"repo": "flexcrm", "writeSet": ["x.txt"], "acceptanceCommands": ["test \"$FLEXCRM_PROFILE\" = \"full\""], "qaSuites": [], "extraHandoffChecks": {"okFlag": {"op": "==", "value": True}}}},
            }
            res = eco.run_gate(state, "P10", repo, base, hf, ops, run_acceptance=True)
            self.assertTrue(res["ok"], res["errors"])

    def test_review_failure_records_findings_and_resume_uses_repair(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            state = root / "state"
            cms = root / "flexcms"
            _init_git_repo(cms)
            rev_log = root / "rev.log"
            rev_log.write_text(
                '{"result":"{\\"verdict\\":\\"changes\\",\\"summary\\":\\"bad\\",\\"findings\\":[{\\"id\\":\\"R1\\",\\"criterion\\":\\"S\\",\\"where\\":\\"a.php\\",\\"fix\\":\\"fix it\\"}]}"}\n',
                encoding="utf-8",
            )
            ops = {
                "format": "flexcms.eco.operations.v1",
                "repos": {"flexcms": {"path": str(cms), "integrationBranch": "eco/unification-v1", "worktreeRoot": str(root / "wt"), "vendorReadOnlyPrefix": "extra/vendors/"}},
                "executionOrder": ["P01"],
                "diagnoseAgent": {"engine": "agy", "model": "gemini-4-neon-high", "effort": "high"},
                "reviewAgent": {"engine": "agy", "model": "gemini-4-neon-high", "effort": "high"},
                "phases": {"P01": {"title": "t", "wave": "W1", "repo": "flexcms", "readOnlyRepos": [], "dependsOn": [], "after": None, "feeds": None, "executor": {"engine": "agy", "model": "gemini-pro-orchestrator-neon", "effort": "high"}, "timeoutSeconds": 60, "commitPrefix": "feat: ", "writeSet": ["a.txt"], "artifacts": [], "qaSuites": ["vendor-verify"], "acceptanceCommands": [], "criteria": {k: "ok" for k in eco.KEYS}, "extraHandoffChecks": {"okFlag": {"op": "==", "value": True}}}},
            }

            def fake_launch(**kw: object) -> dict[str, object]:
                role = str(kw["role"])
                if role == "review":
                    return {"exitCode": 0, "log": str(rev_log)}
                tree = Path(str(kw["tree"]))
                (tree / "a.txt").write_text("v1\n", encoding="utf-8")
                subprocess.run(["git", "-C", str(tree), "add", "a.txt"], check=True, capture_output=True)
                subprocess.run(["git", "-C", str(tree), "commit", "-m", "v1"], check=True, capture_output=True)
                cand = subprocess.run(["git", "-C", str(tree), "rev-parse", "HEAD"], check=True, text=True, capture_output=True).stdout.strip()
                Path(str(kw["handoff_path"])).write_text(
                    json.dumps({"phase": "P01", "repo": "flexcms", "BASE_SHA": str(kw["base_sha"]), "CANDIDATE_SHA": cand, "qaExitCode": 0, "pgExitCode": 0, "vendorVerifyExitCode": 0, "deferred": [], "checks": {k: "ok" for k in eco.KEYS}, "okFlag": True}),
                    encoding="utf-8",
                )
                return {"exitCode": 0, "log": ""}

            orig_run_gate = eco.run_gate
            with (
                mock.patch.object(eco_runner.w1, "sample", return_value=("OK", {})),
                mock.patch.object(eco_runner.eco, "verify_or_render", return_value=[]),
                mock.patch.object(eco_runner, "pin_plan_digest", return_value="0" * 64),
                mock.patch.object(eco_runner, "ensure_pipeline_signing_key", return_value=(root / "k", root / "p")),
                mock.patch.object(eco_runner, "refresh_worktree_vendors", return_value=None),
                mock.patch.object(eco_runner, "ensure_compose_services", return_value=None),
                mock.patch.object(eco_runner.eco_agents, "launch", side_effect=fake_launch),
                mock.patch.object(eco_runner.eco, "run_gate", side_effect=lambda st, pid, tr, b, hf, op, **kw: orig_run_gate(st, pid, tr, b, hf, op, run_acceptance=False)),
                mock.patch.object(eco_runner.eco, "REPO_ROOT", root / "fake-plan-root"),
            ):
                rc = eco_runner.run_phase_sequence(state, ops, "P01", "P01", with_review=True)
            self.assertEqual(rc, 1)
            q = eco.EcoQueue.load(state, ops)
            self.assertEqual(q.phases["P01"]["stage"], "paused")
            self.assertIn("R1", q.phases["P01"]["lastError"])
            self.assertIn("fix it", q.phases["P01"]["lastError"])

    def test_resolve_repo_path_relative_and_env_override(self) -> None:
        with mock.patch.dict("os.environ", {}, clear=True):
            self.assertEqual(eco.resolve_repo_path("flexcms", {"path": "."}), eco.REPO_ROOT.resolve())
            self.assertEqual(
                eco.resolve_repo_path("flexcrm", {"path": "../flexcrm"}),
                (eco.REPO_ROOT / "../flexcrm").resolve(),
            )
        with tempfile.TemporaryDirectory() as tmp:
            override = Path(tmp) / "custom-crm"
            override.mkdir()
            with mock.patch.dict("os.environ", {"FLEXCRM_REPO_PATH": str(override)}, clear=False):
                self.assertEqual(eco.resolve_repo_path("flexcrm", {"path": "../flexcrm"}), override.resolve())

    def test_assert_base_ref_allows_descendant_commits_and_rejects_unrelated(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            repo = Path(tmp) / "crm"
            base_a = _init_git_repo(repo)
            (repo / "extra.txt").write_text("commit B\n", encoding="utf-8")
            subprocess.run(["git", "-C", str(repo), "add", "extra.txt"], check=True, capture_output=True)
            subprocess.run(["git", "-C", str(repo), "commit", "-m", "commit B"], check=True, capture_output=True)

            resolved = eco_runner.assert_base_ref(
                "flexcrm",
                {"path": str(repo), "baseRef": "main", "baseSha": base_a[:8]},
            )
            self.assertEqual(resolved, "main")

            with self.assertRaises(RuntimeError):
                eco_runner.assert_base_ref(
                    "flexcrm",
                    {"path": str(repo), "baseRef": "main", "baseSha": "deadbeef"},
                )

    def test_prompt_truncates_oversized_note_text(self) -> None:
        _, ops = eco.load_specs()
        huge = "X" * (eco_agents.MAX_NOTE_BYTES + 5000)
        prompt = eco_agents.compose_prompt(
            phase_id="P01",
            role="repair",
            base_sha="0" * 40,
            handoff_path=Path("/tmp/handoff.json"),
            ops=ops,
            note_text=huge,
        )
        self.assertIn("...[truncated]", prompt)
        self.assertLess(len(prompt.encode("utf-8")), eco_agents.MAX_AGY_ARG_BYTES)

    def test_match_writeset_globs_and_dotfiles(self) -> None:
        pats = ["composer.json", ".gitignore", "core/**", "apps/*/composer.json"]
        self.assertTrue(eco.match_writeset("composer.json", pats))
        self.assertTrue(eco.match_writeset(".gitignore", pats))
        self.assertFalse(eco.match_writeset("gitignore", pats))
        self.assertTrue(eco.match_writeset("./.gitignore", pats))
        self.assertTrue(eco.match_writeset("core/sdk/src/ModuleContract.php", pats))
        self.assertTrue(eco.match_writeset("apps/crm/composer.json", pats))
        # `*` must NOT cross `/`.
        self.assertFalse(eco.match_writeset("apps/a/b/composer.json", pats))
        self.assertFalse(eco.match_writeset("extra/vendors/packman/src/A.php", pats))
        self.assertFalse(eco.match_writeset("apps/crm/src/Foo.php", pats))

    def test_strict_bool_vs_int_handoff_check(self) -> None:
        self.assertFalse(eco.strict_int_check(False, "==", 0))
        self.assertFalse(eco.strict_int_check(True, "==", 1))
        self.assertTrue(eco.strict_int_check(0, "==", 0))
        self.assertTrue(eco.strict_int_check(True, "==", True))

    def test_queue_state_machine_14_phases_and_reopen(self) -> None:
        _, ops = eco.load_specs()
        q = eco.EcoQueue(ops)
        self.assertEqual(q.next_phase(), "P01")
        for pid in ops["executionOrder"]:
            q.apply({"event": "start", "phase": pid, "base": "a" * 40})
            q.apply({"event": "gate_pass", "phase": pid, "candidate": "b" * 40, "nextPhaseNotes": "ok"})
            q.apply({"event": "finish", "phase": pid})
        self.assertIsNone(q.next_phase())
        q.apply({"event": "complete"})
        self.assertTrue(q.complete)

        q.apply({"event": "reopen", "phase": "P09", "reason": "re-run after upstream fix"})
        self.assertFalse(q.complete)
        self.assertEqual(q.next_phase(), "P09")
        self.assertEqual(q.phases["P09"]["attempts"], 0)
        self.assertEqual(q.phases["P09"]["lastError"], "re-run after upstream fix")

    def test_gate_enforces_writeset_and_vendor_readonly_and_renames(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            state = root / "state"
            state.mkdir()
            repo = root / "repo"
            base = _init_git_repo(repo)
            (repo / "extra/vendors/packman").mkdir(parents=True)
            (repo / "extra/vendors/packman/bad.php").write_text("<?php\n", encoding="utf-8")
            subprocess.run(["git", "-C", str(repo), "mv", "README.md", "MOVED.md"], check=True, capture_output=True)
            subprocess.run(["git", "-C", str(repo), "add", "."], check=True, capture_output=True)
            subprocess.run(["git", "-C", str(repo), "commit", "-m", "bad vendor edit and rename"], check=True, capture_output=True)
            cand = subprocess.run(["git", "-C", str(repo), "rev-parse", "HEAD"], check=True, text=True, capture_output=True).stdout.strip()
            handoff = state / "handoff.json"
            handoff.write_text(
                json.dumps(
                    {
                        "phase": "P02",
                        "repo": "flexcms",
                        "BASE_SHA": base,
                        "CANDIDATE_SHA": cand,
                        "qaExitCode": False,
                        "pgExitCode": 0,
                        "vendorVerifyExitCode": 0,
                        "deferred": [],
                        "checks": {k: "ok" for k in eco.KEYS},
                        "sdkFrameworkImports": 0,
                    }
                ),
                encoding="utf-8",
            )
            _, ops = eco.load_specs()
            res = eco.run_gate(state, "P02", repo, base, handoff, ops, run_acceptance=False)
            self.assertFalse(res["ok"])
            joined = "\n".join(res["errors"])
            self.assertIn("Out-of-writeSet", joined)
            self.assertIn("README.md", joined)
            self.assertIn("MOVED.md", joined)
            self.assertIn("Read-only vendor modified", joined)
            self.assertIn("strict int 0", joined)

    def test_p09_vendor_deletions_allows_d_only(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            state = root / "state"
            state.mkdir()
            repo = root / "repo"
            _init_git_repo(repo)
            (repo / "extra/vendors/commerz").mkdir(parents=True)
            (repo / "extra/vendors/commerz/a.php").write_text("<?php\n", encoding="utf-8")
            (repo / "extra/vendors/packman").mkdir(parents=True)
            (repo / "extra/vendors/packman/b.php").write_text("<?php\n", encoding="utf-8")
            subprocess.run(["git", "-C", str(repo), "add", "."], check=True, capture_output=True)
            subprocess.run(["git", "-C", str(repo), "commit", "-m", "seed vendors"], check=True, capture_output=True)
            base = subprocess.run(["git", "-C", str(repo), "rev-parse", "HEAD"], check=True, text=True, capture_output=True).stdout.strip()

            # Case 1: Delete inside extra/vendors/commerz/ -> ALLOWED
            subprocess.run(["git", "-C", str(repo), "rm", "-r", "extra/vendors/commerz"], check=True, capture_output=True)
            subprocess.run(["git", "-C", str(repo), "commit", "-m", "drop commerz"], check=True, capture_output=True)
            cand_ok = subprocess.run(["git", "-C", str(repo), "rev-parse", "HEAD"], check=True, text=True, capture_output=True).stdout.strip()
            hf = state / "handoff-ok.json"
            hf.write_text(
                json.dumps(
                    {
                        "phase": "P09",
                        "repo": "flexcms",
                        "BASE_SHA": base,
                        "CANDIDATE_SHA": cand_ok,
                        "qaExitCode": 0,
                        "pgExitCode": 0,
                        "vendorVerifyExitCode": 0,
                        "deferred": [],
                        "checks": {k: "ok" for k in eco.KEYS},
                        "baseVendorCount": 6,
                        "extractedRepoReceiptsCount": 3,
                    }
                ),
                encoding="utf-8",
            )
            _, ops = eco.load_specs()
            res_ok = eco.run_gate(state, "P09", repo, base, hf, ops, run_acceptance=False)
            self.assertTrue(res_ok["ok"], res_ok["errors"])

            # Case 2: Modify inside extra/vendors/commerz/ -> REJECTED
            subprocess.run(["git", "-C", str(repo), "reset", "--hard", base], check=True, capture_output=True)
            (repo / "extra/vendors/commerz/a.php").write_text("<?php // mutated\n", encoding="utf-8")
            subprocess.run(["git", "-C", str(repo), "add", "."], check=True, capture_output=True)
            subprocess.run(["git", "-C", str(repo), "commit", "-m", "mutate commerz"], check=True, capture_output=True)
            cand_mut = subprocess.run(["git", "-C", str(repo), "rev-parse", "HEAD"], check=True, text=True, capture_output=True).stdout.strip()
            hf_mut = state / "handoff-mut.json"
            hf_mut.write_text(
                json.dumps(
                    {
                        "phase": "P09",
                        "repo": "flexcms",
                        "BASE_SHA": base,
                        "CANDIDATE_SHA": cand_mut,
                        "qaExitCode": 0,
                        "pgExitCode": 0,
                        "vendorVerifyExitCode": 0,
                        "deferred": [],
                        "checks": {k: "ok" for k in eco.KEYS},
                        "baseVendorCount": 6,
                        "extractedRepoReceiptsCount": 3,
                    }
                ),
                encoding="utf-8",
            )
            res_mut = eco.run_gate(state, "P09", repo, base, hf_mut, ops, run_acceptance=False)
            self.assertFalse(res_mut["ok"])
            self.assertTrue(any("status=M" in e for e in res_mut["errors"]), res_mut["errors"])

            # Case 3: Delete inside extra/vendors/packman/ -> REJECTED
            subprocess.run(["git", "-C", str(repo), "reset", "--hard", base], check=True, capture_output=True)
            subprocess.run(["git", "-C", str(repo), "rm", "-r", "extra/vendors/packman"], check=True, capture_output=True)
            subprocess.run(["git", "-C", str(repo), "commit", "-m", "drop packman"], check=True, capture_output=True)
            cand_pk = subprocess.run(["git", "-C", str(repo), "rev-parse", "HEAD"], check=True, text=True, capture_output=True).stdout.strip()
            hf_pk = state / "handoff-pk.json"
            hf_pk.write_text(
                json.dumps(
                    {
                        "phase": "P09",
                        "repo": "flexcms",
                        "BASE_SHA": base,
                        "CANDIDATE_SHA": cand_pk,
                        "qaExitCode": 0,
                        "pgExitCode": 0,
                        "vendorVerifyExitCode": 0,
                        "deferred": [],
                        "checks": {k: "ok" for k in eco.KEYS},
                        "baseVendorCount": 6,
                        "extractedRepoReceiptsCount": 3,
                    }
                ),
                encoding="utf-8",
            )
            res_pk = eco.run_gate(state, "P09", repo, base, hf_pk, ops, run_acceptance=False)
            self.assertFalse(res_pk["ok"])
            self.assertTrue(any("packman" in e for e in res_pk["errors"]), res_pk["errors"])

    def test_gate_catches_acceptance_timeout(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            state = root / "state"
            state.mkdir()
            repo = root / "repo"
            base = _init_git_repo(repo)
            (repo / "cms.txt").write_text("ok\n", encoding="utf-8")
            subprocess.run(["git", "-C", str(repo), "add", "."], check=True, capture_output=True)
            subprocess.run(["git", "-C", str(repo), "commit", "-m", "change"], check=True, capture_output=True)
            cand = subprocess.run(["git", "-C", str(repo), "rev-parse", "HEAD"], check=True, text=True, capture_output=True).stdout.strip()
            hf = state / "handoff.json"
            hf.write_text(
                json.dumps(
                    {
                        "phase": "P01",
                        "repo": "flexcms",
                        "BASE_SHA": base,
                        "CANDIDATE_SHA": cand,
                        "qaExitCode": 0,
                        "pgExitCode": 0,
                        "vendorVerifyExitCode": 0,
                        "deferred": [],
                        "checks": {k: "ok" for k in eco.KEYS},
                        "okFlag": True,
                    }
                ),
                encoding="utf-8",
            )
            ops = {
                "qaTimeoutSeconds": 1,
                "repos": {"flexcms": {"vendorReadOnlyPrefix": "extra/vendors/"}},
                "phases": {
                    "P01": {
                        "repo": "flexcms",
                        "writeSet": ["cms.txt"],
                        "acceptanceCommands": ["sleep 5"],
                        "qaSuites": ["vendor-verify"],
                        "extraHandoffChecks": {"okFlag": {"op": "==", "value": True}},
                    }
                },
            }
            real_run = subprocess.run

            def side_effect(cmd: object, *args: object, **kwargs: object) -> subprocess.CompletedProcess[str]:
                if isinstance(cmd, list) and cmd[:3] == ["bash", "-euo", "pipefail"]:
                    raise subprocess.TimeoutExpired(cmd=cmd, timeout=1)
                if isinstance(cmd, list) and str(eco.QA_WRAPPER) in cmd[0]:
                    return subprocess.CompletedProcess(cmd, 0, "", "")
                return real_run(cmd, *args, **kwargs)  # type: ignore[arg-type]

            with mock.patch.object(eco.subprocess, "run", side_effect=side_effect):
                res = eco.run_gate(state, "P01", repo, base, hf, ops, run_acceptance=True)
            self.assertFalse(res["ok"])
            self.assertTrue(any("timed out" in e for e in res["errors"]), res["errors"])

    def test_parse_review_verdict_resists_echoed_prompt(self) -> None:
        echoed_pass = (
            'Prompt echo: {"verdict": "pass", "summary": "echoed", "findings": []}\n'
            'Actual review result:\n'
            '{"verdict": "changes", "summary": "real issue", "findings": [{"id": "R1", "criterion": "S", "where": "a.php", "fix": "fix"}]}\n'
        )
        parsed = eco_runner.parse_review_verdict(echoed_pass)
        self.assertIsNotNone(parsed)
        self.assertEqual(parsed["verdict"], "changes")

        clean_pass = 'Notes...\n{"verdict": "pass", "summary": "clean", "findings": []}\n'
        self.assertEqual(eco_runner.parse_review_verdict(clean_pass)["verdict"], "pass")  # type: ignore[index]

        self.assertIsNone(eco_runner.parse_review_verdict('only {"verdict": "pass"} without findings'))

    def test_dual_repo_sequential_merge_and_artifact_preservation(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            state = root / "state"
            cms = root / "flexcms"
            crm = root / "flexcrm"
            _init_git_repo(cms)
            (cms / ".gitignore").write_text("build/\n", encoding="utf-8")
            subprocess.run(["git", "-C", str(cms), "add", ".gitignore"], check=True, capture_output=True)
            subprocess.run(["git", "-C", str(cms), "commit", "-m", "ignore build"], check=True, capture_output=True)
            _init_git_repo(crm)

            ops = {
                "format": "flexcms.eco.operations.v1",
                "repos": {
                    "flexcms": {"path": str(cms), "integrationBranch": "eco/unification-v1", "worktreeRoot": str(root / "wt"), "vendorReadOnlyPrefix": "extra/vendors/"},
                    "flexcrm": {"path": str(crm), "integrationBranch": "eco/unification-v1", "worktreeRoot": str(root / "wt"), "vendorReadOnlyPrefix": ".private-vendor/"},
                },
                "executionOrder": ["P09", "P10"],
                "diagnoseAgent": {"engine": "agy", "model": "gemini-4-neon-high", "effort": "high"},
                "reviewAgent": {"engine": "agy", "model": "gemini-4-neon-high", "effort": "high"},
                "phases": {
                    "P09": {
                        "title": "CMS step",
                        "wave": "W3",
                        "repo": "flexcms",
                        "readOnlyRepos": [],
                        "dependsOn": [],
                        "after": None,
                        "feeds": "P10",
                        "executor": {"engine": "agy", "model": "gemini-pro-orchestrator-neon", "effort": "high"},
                        "timeoutSeconds": 60,
                        "commitPrefix": "feat(eco/P09): ",
                        "writeSet": ["cms.txt"],
                        "vendorSyncAllowed": False,
                        "vendorDeletions": [],
                        "artifacts": ["build/platform-dist"],
                        "qaSuites": ["vendor-verify"],
                        "acceptanceCommands": [],
                        "criteria": {k: "ok" for k in eco.KEYS},
                        "extraHandoffChecks": {"baseVendorCount": {"op": "==", "value": 6}},
                    },
                    "P10": {
                        "title": "CRM step",
                        "wave": "W4",
                        "repo": "flexcrm",
                        "readOnlyRepos": ["flexcms"],
                        "dependsOn": ["P09"],
                        "after": "P09",
                        "feeds": None,
                        "executor": {"engine": "agy", "model": "gemini-pro-orchestrator-neon", "effort": "high"},
                        "timeoutSeconds": 60,
                        "commitPrefix": "feat(eco/P10): ",
                        "writeSet": ["crm.txt"],
                        "vendorSyncAllowed": False,
                        "vendorDeletions": [],
                        "artifacts": [],
                        "qaSuites": ["gate"],
                        "acceptanceCommands": [],
                        "criteria": {k: "ok" for k in eco.KEYS},
                        "extraHandoffChecks": {"platformLockVerified": {"op": "==", "value": True}},
                    },
                },
            }

            def fake_launch(**kw: object) -> dict[str, object]:
                pid = str(kw["phase_id"])
                tree = Path(str(kw["tree"]))
                base_sha = str(kw["base_sha"])
                handoff_path = Path(str(kw["handoff_path"]))
                fname = "cms.txt" if pid == "P09" else "crm.txt"
                (tree / fname).write_text("done\n", encoding="utf-8")
                if pid == "P09":
                    dist = tree / "build" / "platform-dist"
                    dist.mkdir(parents=True, exist_ok=True)
                    (dist / "packages.json").write_text('{"packages":{}}\n', encoding="utf-8")
                subprocess.run(["git", "-C", str(tree), "add", fname], check=True, capture_output=True)
                cp = subprocess.run(["git", "-C", str(tree), "commit", "-m", f"feat {pid}"], text=True, capture_output=True)
                if cp.returncode != 0:
                    raise AssertionError(f"git commit failed: {cp.stdout}\n{cp.stderr}")
                cand = subprocess.run(["git", "-C", str(tree), "rev-parse", "HEAD"], check=True, text=True, capture_output=True).stdout.strip()
                payload: dict[str, object] = {
                    "phase": pid,
                    "repo": "flexcms" if pid == "P09" else "flexcrm",
                    "BASE_SHA": base_sha,
                    "CANDIDATE_SHA": cand,
                    "deferred": [],
                    "checks": {k: "ok" for k in eco.KEYS},
                    "nextPhaseNotes": f"from {pid}",
                }
                if pid == "P09":
                    payload.update({"qaExitCode": 0, "pgExitCode": 0, "vendorVerifyExitCode": 0, "baseVendorCount": 6})
                else:
                    payload.update({"gateExitCode": 0, "platformLockVerified": True})
                handoff_path.write_text(json.dumps(payload), encoding="utf-8")
                return {"exitCode": 0, "log": ""}

            orig_run_gate = eco.run_gate

            def fake_run_gate(st: Path, pid: str, tr: Path, b: str, hf: Path, op: dict[str, object], run_acceptance: bool = False, extra_env: dict[str, str] | None = None) -> dict[str, object]:
                return orig_run_gate(st, pid, tr, b, hf, op, run_acceptance=False)

            with (
                mock.patch.object(eco_runner.w1, "sample", return_value=("OK", {})),
                mock.patch.object(eco_runner.eco, "verify_or_render", return_value=[]),
                mock.patch.object(eco_runner.eco_agents, "launch", side_effect=fake_launch),
                mock.patch.object(eco_runner.eco, "run_gate", side_effect=fake_run_gate),
                mock.patch.object(eco_runner.eco, "REPO_ROOT", root / "fake-plan-root"),
                mock.patch.object(eco_runner, "pin_plan_digest", return_value="0" * 64),
                mock.patch.object(eco_runner, "ensure_pipeline_signing_key", return_value=(root / "k", root / "p")),
                mock.patch.object(eco_runner, "refresh_worktree_vendors", return_value=None),
                mock.patch.object(eco_runner, "ensure_compose_services", return_value=None),
            ):
                rc = eco_runner.run_phase_sequence(state, ops, "P09", "P10")
            self.assertEqual(rc, 0)
            q = eco.EcoQueue.load(state, ops)
            self.assertTrue(q.complete)
            self.assertEqual(q.phases["P09"]["stage"], "done")
            self.assertEqual(q.phases["P10"]["stage"], "done")
            # Artifact preserved despite worktree cleanup!
            preserved = state / "artifacts" / "P09" / "build" / "platform-dist" / "packages.json"
            self.assertTrue(preserved.is_file())
            self.assertTrue((state / "artifacts" / "P09" / "manifest.sha256").is_file())

    def test_resume_preserves_original_base_and_uses_repair_role(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            state = root / "state"
            cms = root / "flexcms"
            orig_base = _init_git_repo(cms)
            eco.init_state(state)
            eco.append_event(state, {"event": "start", "phase": "P01", "repo": "flexcms", "base": orig_base})
            eco.append_event(state, {"event": "gate_fail", "phase": "P01", "attempt": 1, "error": "fix missing test"})
            eco.append_event(state, {"event": "pause", "phase": "P01", "reason": "fix missing test"})

            ops = {
                "format": "flexcms.eco.operations.v1",
                "repos": {
                    "flexcms": {"path": str(cms), "integrationBranch": "eco/unification-v1", "worktreeRoot": str(root / "wt"), "vendorReadOnlyPrefix": "extra/vendors/"},
                },
                "executionOrder": ["P01"],
                "diagnoseAgent": {"engine": "agy", "model": "gemini-4-neon-high", "effort": "high"},
                "reviewAgent": {"engine": "agy", "model": "gemini-4-neon-high", "effort": "high"},
                "phases": {
                    "P01": {
                        "title": "Resume test",
                        "wave": "W1",
                        "repo": "flexcms",
                        "readOnlyRepos": [],
                        "dependsOn": [],
                        "after": None,
                        "feeds": None,
                        "executor": {"engine": "agy", "model": "gemini-pro-orchestrator-neon", "effort": "high"},
                        "timeoutSeconds": 60,
                        "commitPrefix": "feat(eco/P01): ",
                        "writeSet": ["a.txt"],
                        "vendorSyncAllowed": False,
                        "vendorDeletions": [],
                        "artifacts": [],
                        "qaSuites": ["vendor-verify"],
                        "acceptanceCommands": [],
                        "criteria": {k: "ok" for k in eco.KEYS},
                        "extraHandoffChecks": {"okFlag": {"op": "==", "value": True}},
                    },
                },
            }

            seen: dict[str, object] = {}

            def fake_launch(**kw: object) -> dict[str, object]:
                seen["role"] = kw["role"]
                seen["base_sha"] = kw["base_sha"]
                seen["note_text"] = kw["note_text"]
                tree = Path(str(kw["tree"]))
                (tree / "a.txt").write_text("fixed\n", encoding="utf-8")
                subprocess.run(["git", "-C", str(tree), "add", "a.txt"], check=True, capture_output=True)
                subprocess.run(["git", "-C", str(tree), "commit", "-m", "fix"], check=True, capture_output=True)
                cand = subprocess.run(["git", "-C", str(tree), "rev-parse", "HEAD"], check=True, text=True, capture_output=True).stdout.strip()
                Path(str(kw["handoff_path"])).write_text(
                    json.dumps(
                        {
                            "phase": "P01",
                            "repo": "flexcms",
                            "BASE_SHA": str(kw["base_sha"]),
                            "CANDIDATE_SHA": cand,
                            "qaExitCode": 0,
                            "pgExitCode": 0,
                            "vendorVerifyExitCode": 0,
                            "deferred": [],
                            "checks": {k: "ok" for k in eco.KEYS},
                            "okFlag": True,
                        }
                    ),
                    encoding="utf-8",
                )
                return {"exitCode": 0, "log": ""}

            orig_run_gate = eco.run_gate

            def fake_run_gate(st: Path, pid: str, tr: Path, b: str, hf: Path, op: dict[str, object], run_acceptance: bool = False, extra_env: dict[str, str] | None = None) -> dict[str, object]:
                return orig_run_gate(st, pid, tr, b, hf, op, run_acceptance=False)

            with (
                mock.patch.object(eco_runner.w1, "sample", return_value=("OK", {})),
                mock.patch.object(eco_runner.eco, "verify_or_render", return_value=[]),
                mock.patch.object(eco_runner.eco_agents, "launch", side_effect=fake_launch),
                mock.patch.object(eco_runner.eco, "run_gate", side_effect=fake_run_gate),
                mock.patch.object(eco_runner.eco, "REPO_ROOT", root / "fake-plan-root"),
                mock.patch.object(eco_runner, "pin_plan_digest", return_value="0" * 64),
                mock.patch.object(eco_runner, "ensure_pipeline_signing_key", return_value=(root / "k", root / "p")),
                mock.patch.object(eco_runner, "refresh_worktree_vendors", return_value=None),
                mock.patch.object(eco_runner, "ensure_compose_services", return_value=None),
            ):
                rc = eco_runner.run_phase_sequence(state, ops, "P01", "P01", resume=True)

            self.assertEqual(rc, 0)
            self.assertEqual(seen["role"], "repair")
            self.assertEqual(seen["base_sha"], orig_base)
            self.assertIn("fix missing test", str(seen["note_text"]))


if __name__ == "__main__":
    unittest.main()
