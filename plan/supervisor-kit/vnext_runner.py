#!/usr/bin/env python3
"""End-to-end sequential 12-agent runner for FlexCMS vNext (P01 -> P12).

One dedicated agent per phase:
  1. Create isolated linked git worktree from vnext/architecture-v2.
  2. Run phase agent (codex or agy) to implement, verify in Docker PHP 8.5.13 + PG 17, commit, write handoff.json.
  3. Run deterministic `vnext.py gate --run-acceptance`.
  4. Retry up to --max-attempts with exact gate errors if needed; on exhaustion run read-only diagnose and pause.
  5. Optional read-only review agent (--with-review).
  6. Fast-forward merge into vnext/architecture-v2, clean worktree, advance to next phase.
"""
from __future__ import annotations

import argparse
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import time
from typing import Any

KIT_DIR = Path(__file__).resolve().parent
if str(KIT_DIR) not in sys.path:
    sys.path.insert(0, str(KIT_DIR))

import vnext  # noqa: E402
import vnext_agents  # noqa: E402
import w1  # noqa: E402


def git(cwd: Path, *args: str, check: bool = True) -> subprocess.CompletedProcess[str]:
    return subprocess.run(
        ["git", "-C", str(cwd), *args],
        text=True,
        capture_output=True,
        check=check,
    )


def ensure_integration_branch(repo: Path, branch: str, base_ref: str = "HEAD") -> str:
    exists = git(repo, "show-ref", "--verify", "--quiet", f"refs/heads/{branch}", check=False).returncode == 0
    if not exists:
        git(repo, "branch", branch, base_ref)
    return git(repo, "rev-parse", branch).stdout.strip()


def prepare_worktree(repo: Path, worktree_root: Path, phase_id: str, integration_branch: str) -> tuple[Path, str]:
    worktree_root.mkdir(parents=True, exist_ok=True)
    branch = f"vnext/{phase_id}"
    wt = worktree_root / f"flexcms-vnext-{phase_id}"
    base_sha = git(repo, "rev-parse", integration_branch).stdout.strip()

    if wt.exists():
        return wt.resolve(), git(wt, "rev-parse", "HEAD").stdout.strip()

    branch_exists = git(repo, "show-ref", "--verify", "--quiet", f"refs/heads/{branch}", check=False).returncode == 0
    if branch_exists:
        git(repo, "worktree", "add", str(wt), branch)
    else:
        git(repo, "worktree", "add", "-b", branch, str(wt), base_sha)

    # Hardlink-clone vendor/ from main repo if present so Composer/PHPUnit start warm
    src_vendor = repo / "vendor"
    dst_vendor = wt / "vendor"
    if src_vendor.is_dir() and not dst_vendor.exists():
        rc = subprocess.call(["cp", "-al", str(src_vendor), str(dst_vendor)])
        if rc != 0:
            shutil.rmtree(dst_vendor, ignore_errors=True)
    return wt.resolve(), base_sha


def merge_and_cleanup(repo: Path, wt: Path, phase_id: str, integration_branch: str, candidate: str, cleanup: bool) -> str:
    branch = f"vnext/{phase_id}"
    # Update integration branch safely via fast-forward without switching main checkout if dirty
    cur_branch = git(repo, "branch", "--show-current").stdout.strip()
    if cur_branch == integration_branch:
        git(repo, "merge", "--ff-only", candidate)
    else:
        # Advance integration branch ref strictly if candidate is a fast-forward descendant
        current_int = git(repo, "rev-parse", integration_branch).stdout.strip()
        is_ff = git(repo, "merge-base", "--is-ancestor", current_int, candidate, check=False).returncode == 0
        if not is_ff:
            raise RuntimeError(f"Candidate {candidate[:12]} is not fast-forward from {integration_branch} ({current_int[:12]})")
        git(repo, "update-ref", f"refs/heads/{integration_branch}", candidate, current_int)

    if cleanup:
        git(repo, "worktree", "remove", "--force", str(wt), check=False)
        git(repo, "branch", "-D", branch, check=False)
    return git(repo, "rev-parse", integration_branch).stdout.strip()


def run_phase_sequence(
    repo: Path,
    state: Path,
    ops: dict[str, Any],
    start_phase: str,
    end_phase: str,
    engine_override: str | None = None,
    model_override: str | None = None,
    effort_override: str | None = None,
    max_attempts: int = 2,
    with_review: bool = False,
    cleanup: bool = True,
    resume: bool = False,
    dry_run: bool = False,
) -> int:
    order: list[str] = list(ops["executionOrder"])
    start_idx = order.index(start_phase)
    end_idx = order.index(end_phase)
    vnext.require(start_idx <= end_idx, f"Invalid range: {start_phase}..{end_phase}")
    selected = order[start_idx : end_idx + 1]
    integration_branch = ops["integrationBranch"]
    wt_root = (repo / ops.get("worktreeRoot", "../.wt")).resolve()

    if dry_run:
        plan = []
        for pid in selected:
            ph = ops["phases"][pid]
            ex = ph["executor"]
            eff_engine = engine_override or ex["engine"]
            eff_model = model_override or ex["model"]
            eff_orch = (
                ex.get("orchestrator") or ops["engines"]["agy"].get("defaultOrchestrator")
                if eff_engine == "agy" and eff_model.startswith("gemini-pro-orchestrator")
                else None
            )
            entry: dict[str, Any] = {
                "phase": pid,
                "title": ph["title"],
                "engine": eff_engine,
                "model": eff_model,
                "effort": effort_override or ex["effort"],
                "timeoutSeconds": ph["timeoutSeconds"],
                "vendorReadOnlyMode": ph["vendorReadOnlyMode"],
                "qaSuites": ph["qaSuites"],
                "worktree": str(wt_root / f"flexcms-vnext-{pid}"),
                "branch": f"vnext/{pid}",
            }
            if eff_orch:
                entry["orchestrator"] = eff_orch
            plan.append(entry)
        print(
            json.dumps(
                {
                    "mode": "dry-run",
                    "integrationBranch": integration_branch,
                    "serial": True,
                    "maxAttempts": max_attempts,
                    "withReview": with_review,
                    "phases": plan,
                },
                ensure_ascii=False,
                indent=2,
            )
        )
        return 0

    state = vnext.init_state(state)
    ensure_integration_branch(repo, integration_branch)

    # Bring up PG 17 once before entering the 12-phase loop
    compose_file = repo / ops["composeFile"]
    if compose_file.is_file():
        subprocess.run(
            ["docker", "compose", "-f", str(compose_file), "up", "-d", "--wait"],
            check=True,
        )

    for pid in selected:
        q = vnext.replay_state(state, ops)
        row = q.rows.get(pid, {})
        if row.get("stage") == "done":
            print(f"[SKIP] {pid} already done ({row.get('integration', '')[:12]})", flush=True)
            continue

        mode, _ = w1.sample(state)
        if mode not in ("OK", "SERIAL"):
            print(f"[STOP] Disk mode is {mode}; refusing to launch {pid}", file=sys.stderr)
            return 2

        ph = ops["phases"][pid]
        ex = ph["executor"]
        engine = engine_override or ex["engine"]
        model = model_override or ex["model"]
        effort = effort_override or ex["effort"]
        orchestrator = (
            ex.get("orchestrator") or ops["engines"]["agy"].get("defaultOrchestrator")
            if engine == "agy" and model.startswith("gemini-pro-orchestrator")
            else None
        )
        wt, current_head = prepare_worktree(repo, wt_root, pid, integration_branch)

        if not row:
            base_sha = git(repo, "rev-parse", integration_branch).stdout.strip()
            vnext.record_event(state, {"kind": "start", "phase": pid, "base": base_sha}, ops)
            role = "executor"
        elif row["stage"] == "paused" and resume:
            base_sha = row["base"]
            vnext.record_event(state, {"kind": "resume", "phase": pid}, ops)
            role = "repair"
        elif row["stage"] in ("active", "repair"):
            base_sha = row["base"]
            role = row["stage"] if row["stage"] == "repair" else "executor"
        elif row["stage"] == "gate_failed" and resume:
            base_sha = row["base"]
            vnext.record_event(state, {"kind": "repair", "phase": pid}, ops)
            role = "repair"
        elif row["stage"] == "approved":
            integ = merge_and_cleanup(repo, wt, pid, integration_branch, row["candidate"], cleanup)
            vnext.record_event(state, {"kind": "finish", "phase": pid, "integration": integ}, ops)
            print(f"[DONE] {pid} merged -> {integ[:12]}", flush=True)
            continue
        else:
            print(f"[STOP] {pid} is in stage={row['stage']}; pass --resume if intended", file=sys.stderr)
            return 1

        prev_id = ph.get("after")
        prev_notes = q.rows.get(prev_id, {}).get("nextPhaseNotes", "") if prev_id else ""
        note_text = ""

        gate_result: dict[str, Any] | None = None
        for attempt in range(1, max_attempts + 1):
            q_now = vnext.replay_state(state, ops)
            cur_attempt = int(q_now.rows[pid]["attempt"])
            handoff_path = state / pid / f"attempt-{cur_attempt}" / "handoff.json"
            handoff_path.parent.mkdir(parents=True, exist_ok=True)
            print(f"[{pid}] Attempt {cur_attempt} ({role}) using {engine}:{model} ({effort}) in {wt}", flush=True)
            msg = vnext_agents.build_agent_message(
                phase_id=pid,
                role=role,
                ops=ops,
                base_sha=base_sha,
                handoff_path=handoff_path,
                prev_notes=prev_notes,
                note_text=note_text,
            )
            code, run_dir = vnext_agents.launch(
                state=state,
                tree=wt,
                phase_id=pid,
                role=role,
                engine=engine,
                model=model,
                effort=effort,
                message=msg,
                timeout_seconds=int(ph["timeoutSeconds"]),
                orchestrator=orchestrator,
            )
            print(f"[{pid}] Agent exited {code} (run={run_dir.name}); running acceptance gate...", flush=True)
            gate_result = vnext.run_gate(
                state=state,
                phase_id=pid,
                tree=wt,
                ops=ops,
                base_override=base_sha,
                handoff_override=handoff_path,
                run_acceptance=True,
            )
            if code == 0 and gate_result["passed"]:
                break

            errs = list(gate_result["errors"])
            if code != 0:
                errs.insert(0, f"Agent CLI exited with code {code} (see {run_dir / 'log'})")
            vnext.record_event(
                state,
                {"kind": "gate_fail", "phase": pid, "candidate": gate_result.get("candidate"), "errors": errs},
                ops,
            )
            if attempt < max_attempts:
                vnext.record_event(state, {"kind": "repair", "phase": pid}, ops)
                role = "repair"
                note_text = "Gate failed. Fix ALL errors below:\n- " + "\n- ".join(errs)
            else:
                diag_cfg = ops["diagnoseAgent"]
                diag_msg = vnext_agents.build_agent_message(
                    phase_id=pid,
                    role="diagnose",
                    ops=ops,
                    base_sha=base_sha,
                    handoff_path=handoff_path,
                    note_text="Gate errors:\n- " + "\n- ".join(errs),
                )
                _, diag_dir = vnext_agents.launch(
                    state=state,
                    tree=wt,
                    phase_id=pid,
                    role="diagnose",
                    engine=diag_cfg["engine"],
                    model=diag_cfg["model"],
                    effort=diag_cfg["effort"],
                    message=diag_msg,
                    timeout_seconds=600,
                )
                diag_text = (diag_dir / "result").read_text(encoding="utf-8") if (diag_dir / "result").exists() else ""
                vnext.record_event(state, {"kind": "diagnose", "phase": pid, "summary": diag_text[:2000]}, ops)
                vnext.record_event(state, {"kind": "pause", "phase": pid, "reason": "; ".join(errs)[:500]}, ops)
                print(
                    f"[PAUSE] {pid} failed after {max_attempts} attempt(s). Diagnose saved in {diag_dir}.\n"
                    f"Resume with: python3 -B plan/supervisor-kit/vnext_runner.py --state {state} --from {pid} --resume",
                    file=sys.stderr,
                )
                return 1

        assert gate_result is not None and gate_result["passed"]

        if with_review:
            rev_cfg = ops["reviewAgent"]
            rev_msg = vnext_agents.build_agent_message(
                phase_id=pid,
                role="review",
                ops=ops,
                base_sha=base_sha,
                handoff_path=Path(gate_result["handoff"]),
            )
            r_code, r_dir = vnext_agents.launch(
                state=state,
                tree=wt,
                phase_id=pid,
                role="review",
                engine=rev_cfg["engine"],
                model=rev_cfg["model"],
                effort=rev_cfg["effort"],
                message=rev_msg,
                timeout_seconds=900,
            )
            rev_out = (r_dir / "result").read_text(encoding="utf-8") if (r_dir / "result").exists() else ""
            if r_code != 0 or '"verdict": "pass"' not in rev_out and '"verdict":"pass"' not in rev_out:
                vnext.record_event(
                    state,
                    {"kind": "pause", "phase": pid, "reason": f"Independent review did not pass (exit {r_code}, {r_dir})"},
                    ops,
                )
                print(f"[PAUSE] {pid} review did not pass: {r_dir}", file=sys.stderr)
                return 1

        vnext.record_event(
            state,
            {
                "kind": "gate_pass",
                "phase": pid,
                "candidate": gate_result["candidate"],
                "handoff": gate_result["handoff"],
                "handoffSha256": gate_result["handoffSha256"],
                "nextPhaseNotes": gate_result["nextPhaseNotes"],
            },
            ops,
        )
        integ = merge_and_cleanup(repo, wt, pid, integration_branch, gate_result["candidate"], cleanup)
        vnext.record_event(state, {"kind": "finish", "phase": pid, "integration": integ}, ops)
        print(f"[DONE] {pid} passed gate & merged -> {integ[:12]}", flush=True)

    final_q = vnext.replay_state(state, ops)
    if final_q.next_phase() is None and not final_q.complete:
        vnext.record_event(state, {"kind": "complete"}, ops)
        print(f"[COMPLETE] All 12 phases merged into {integration_branch}!", flush=True)
    return 0


def main(argv: list[str] | None = None) -> int:
    os.umask(0o077)
    _, ops = vnext.load_specs()
    order = ops["executionOrder"]
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--state", type=Path, default=vnext.DEFAULT_STATE)
    parser.add_argument("--from", dest="start_phase", choices=order, default=order[0])
    parser.add_argument("--to", dest="end_phase", choices=order, default=order[-1])
    parser.add_argument("--engine", choices=("codex", "agy"), default=None)
    parser.add_argument("--model", default=None)
    parser.add_argument("--effort", choices=("low", "medium", "high"), default=None)
    parser.add_argument("--max-attempts", type=int, default=int(ops.get("maxAttempts", 2)))
    parser.add_argument("--with-review", action="store_true")
    parser.add_argument("--no-cleanup", action="store_true")
    parser.add_argument("--resume", action="store_true")
    parser.add_argument("--dry-run", action="store_true")
    args = parser.parse_args(argv)

    return run_phase_sequence(
        repo=vnext.REPO_ROOT,
        state=args.state,
        ops=ops,
        start_phase=args.start_phase,
        end_phase=args.end_phase,
        engine_override=args.engine,
        model_override=args.model,
        effort_override=args.effort,
        max_attempts=args.max_attempts,
        with_review=args.with_review,
        cleanup=not args.no_cleanup,
        resume=args.resume,
        dry_run=args.dry_run,
    )


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (KeyError, ValueError, TypeError, OSError, RuntimeError, subprocess.CalledProcessError) as exc:
        sys.exit(f"VNEXT RUNNER · {exc}")
