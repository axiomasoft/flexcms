#!/usr/bin/env python3
"""Autonomous sequential 14-phase runner for FlexCMS + FlexCRM unification (P01 -> P14).

Resolves each phase's writable repository (`flexcms` or `flexcrm`) from operations.eco.json,
verifies spec sync, baseRef/baseSha, dependsOn completion, artifact SHA-256 manifests, and
plan digest pin, generates an ephemeral pipeline Ed25519 signing key pair, starts compose
services under a pinned project name, creates isolated git worktrees (plus detached
read-only sibling worktrees), safely copies/refreshes vendor trees without touching
`.private-platform`, enforces strict artifact preservation, parses review verdicts strictly
(including JSON-envelope unwrapping), passes review findings into repair on `--resume`,
catches unexpected exceptions as `pause` events, and advances integration branches via ff-only.
"""
from __future__ import annotations

import argparse
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
from typing import Any

KIT_DIR = Path(__file__).resolve().parent
if str(KIT_DIR) not in sys.path:
    sys.path.insert(0, str(KIT_DIR))

import eco  # noqa: E402
import eco_agents  # noqa: E402
import w1  # noqa: E402


def git(cwd: Path, *args: str, check: bool = True) -> subprocess.CompletedProcess[str]:
    return subprocess.run(["git", "-C", str(cwd), *args], text=True, capture_output=True, check=check)


def resolve_orchestrator(
    engine: str,
    model: str,
    ph_executor: dict[str, Any],
    ops: dict[str, Any],
    planner_override: str | None = None,
    exec_model_override: str | None = None,
) -> dict[str, str] | None:
    if engine != "agy" or not model.startswith("gemini-pro-orchestrator"):
        return None
    base_orch = ph_executor.get("orchestrator") or ops.get("engines", {}).get("agy", {}).get("defaultOrchestrator")
    orch: dict[str, str] = dict(base_orch) if base_orch else {}
    if planner_override:
        orch["planner"] = planner_override
    if exec_model_override:
        orch["executor"] = exec_model_override
    return orch or None


def assert_base_ref(repo_name: str, repo_cfg: dict[str, Any]) -> str:
    repo = eco.resolve_repo_path(repo_name, repo_cfg)
    candidate_ref = os.environ.get(f"{repo_name.upper()}_BASE_REF", "").strip() or repo_cfg.get("baseRef") or "HEAD"
    resolved_ref = ""
    for ref in (candidate_ref, f"origin/{candidate_ref}", "HEAD"):
        res = git(repo, "rev-parse", "--verify", f"{ref}^{{commit}}", check=False)
        if res.returncode == 0:
            resolved_ref = ref
            break
    if not resolved_ref:
        raise RuntimeError(f"[{repo_name}] Could not resolve any valid base ref (tried {candidate_ref!r}, origin/{candidate_ref!r}, HEAD)")
    base_sha = repo_cfg.get("baseSha")
    if base_sha:
        anc = git(repo, "merge-base", "--is-ancestor", base_sha, resolved_ref, check=False)
        if anc.returncode != 0:
            raise RuntimeError(
                f"[{repo_name}] Required baseSha {base_sha} is not an ancestor of {resolved_ref!r}"
            )
    return resolved_ref


def pin_plan_digest(state: Path, allow_mismatch: bool = False) -> str:
    digest = eco.plan_digest()
    pin_file = state / "plan.sha256"
    if pin_file.is_file():
        recorded = pin_file.read_text(encoding="utf-8").strip()
        if recorded != digest:
            if not allow_mismatch:
                raise RuntimeError(
                    f"Plan digest changed mid-run: pinned={recorded[:12]}, current={digest[:12]}. "
                    "Pass --accept-plan-change to repin explicitly."
                )
            eco.append_event(state, {"event": "plan_repin", "old": recorded, "new": digest})
            pin_file.write_text(digest + "\n", encoding="utf-8")
    else:
        pin_file.write_text(digest + "\n", encoding="utf-8")
    return digest


def ensure_pipeline_signing_key(state: Path) -> tuple[Path, Path]:
    """Generate or reuse an Ed25519 signing key pair for pipeline-profile dist verification."""
    keys_dir = state / "keys"
    keys_dir.mkdir(parents=True, exist_ok=True)
    os.chmod(keys_dir, 0o700)
    priv = keys_dir / "pipeline.key"
    pub = keys_dir / "pipeline.pub"
    if not priv.is_file() or not pub.is_file():
        subprocess.run(
            ["openssl", "genpkey", "-algorithm", "ED25519", "-out", str(priv)],
            check=True,
            capture_output=True,
            text=True,
        )
        os.chmod(priv, 0o600)
        subprocess.run(
            ["openssl", "pkey", "-in", str(priv), "-pubout", "-out", str(pub)],
            check=True,
            capture_output=True,
            text=True,
        )
    return priv.resolve(), pub.resolve()


def ensure_compose_services(repo_name: str, repo_path: Path, repo_cfg: dict[str, Any]) -> None:
    compose_name = repo_cfg.get("composeFile")
    if not compose_name:
        return
    compose_file = repo_path / compose_name
    if not compose_file.is_file():
        return
    project = repo_cfg.get("composeProject") or ("flexcms-test" if repo_name == "flexcms" else "flexcrm-dev")
    subprocess.run(
        ["docker", "compose", "-p", project, "-f", str(compose_file), "up", "-d", "--wait"],
        cwd=str(repo_path),
        check=True,
    )


def ensure_integration_branch(
    repo: Path,
    branch: str,
    base_ref: str = "HEAD",
    base_sha: str | None = None,
) -> str:
    exists = git(repo, "show-ref", "--verify", "--quiet", f"refs/heads/{branch}", check=False).returncode == 0
    if not exists:
        git(repo, "branch", branch, base_ref)
    elif base_sha:
        anc = git(repo, "merge-base", "--is-ancestor", base_sha, branch, check=False)
        if anc.returncode != 0:
            raise RuntimeError(
                f"Existing integration branch {branch!r} does not contain required baseSha {base_sha}"
            )
    return git(repo, "rev-parse", branch).stdout.strip()


def _copy_dir_safe(src: Path, dst: Path) -> None:
    if not src.is_dir() or dst.exists():
        return
    dst.parent.mkdir(parents=True, exist_ok=True)
    rc = subprocess.call(["cp", "-a", "--reflink=auto", str(src), str(dst)])
    if rc != 0:
        shutil.rmtree(dst, ignore_errors=True)
        rc = subprocess.call(["cp", "-a", str(src), str(dst)])
        if rc != 0:
            shutil.rmtree(dst, ignore_errors=True)
            raise RuntimeError(f"Failed to copy {src} -> {dst} (exit {rc})")


def _copy_vendor_trees(repo_name: str, repo: Path, wt: Path) -> None:
    candidates: list[Path] = [repo / "vendor"]
    if repo_name == "flexcrm":
        candidates.extend([
            repo / "tools" / "vendor",
            repo / ".private-vendor",
        ])
        apps_dir = repo / "apps"
        if apps_dir.is_dir():
            for app_vendor in sorted(apps_dir.glob("*/vendor")):
                if app_vendor.is_dir():
                    candidates.append(app_vendor)
    for src in candidates:
        if src.is_dir():
            rel = src.relative_to(repo)
            _copy_dir_safe(src, wt / rel)


def refresh_worktree_vendors(repo_name: str, wt: Path) -> None:
    """Refresh Composer autoloaders/packages inside a newly created worktree."""
    if (wt / "composer.lock").is_file():
        subprocess.run(
            [str(eco.QA_WRAPPER), "--repo", repo_name, "exec", "composer", "install", "--no-interaction", "--no-scripts"],
            cwd=str(wt),
            check=True,
        )
    if repo_name == "flexcrm" and (wt / "tools" / "composer.lock").is_file():
        subprocess.run(
            [
                str(eco.QA_WRAPPER),
                "--repo",
                repo_name,
                "exec",
                "composer",
                "install",
                "--working-dir=tools",
                "--no-interaction",
                "--no-scripts",
            ],
            cwd=str(wt),
            check=True,
        )


def prepare_worktree(
    repo_name: str,
    repo: Path,
    worktree_root: Path,
    phase_id: str,
    integration_branch: str,
    base_override: str | None = None,
    state: Path | None = None,
) -> tuple[Path, str]:
    worktree_root.mkdir(parents=True, exist_ok=True)
    branch = f"eco/{phase_id}"
    wt = worktree_root / f"{repo_name}-eco-{phase_id}"
    base_sha = base_override or git(repo, "rev-parse", integration_branch).stdout.strip()
    marker = (state / phase_id / ".vendor-ready") if state is not None else None

    if wt.exists():
        if marker is None or not marker.is_file():
            _copy_vendor_trees(repo_name, repo, wt)
            refresh_worktree_vendors(repo_name, wt)
            if marker is not None:
                marker.parent.mkdir(parents=True, exist_ok=True)
                marker.write_text("ok\n", encoding="utf-8")
        return wt.resolve(), base_sha

    branch_exists = git(repo, "show-ref", "--verify", "--quiet", f"refs/heads/{branch}", check=False).returncode == 0
    if branch_exists:
        git(repo, "worktree", "add", str(wt), branch)
    else:
        git(repo, "worktree", "add", "-b", branch, str(wt), base_sha)

    _copy_vendor_trees(repo_name, repo, wt)
    refresh_worktree_vendors(repo_name, wt)
    if marker is not None:
        marker.parent.mkdir(parents=True, exist_ok=True)
        marker.write_text("ok\n", encoding="utf-8")
    return wt.resolve(), base_sha


def prepare_readonly_worktrees(
    phase_id: str,
    ro_repos: list[str],
    ops: dict[str, Any],
    worktree_root: Path,
) -> dict[str, Path]:
    paths: dict[str, Path] = {}
    worktree_root.mkdir(parents=True, exist_ok=True)
    for rname in ro_repos:
        rcfg = ops["repos"][rname]
        rpath = eco.resolve_repo_path(rname, rcfg)
        int_branch = rcfg["integrationBranch"]
        has_int = git(rpath, "show-ref", "--verify", "--quiet", f"refs/heads/{int_branch}", check=False).returncode == 0
        target_ref = int_branch if has_int else (rcfg.get("baseRef") or "HEAD")
        ro_wt = worktree_root / f"{rname}-ro-{phase_id}"
        if not ro_wt.exists():
            git(rpath, "worktree", "add", "--detach", str(ro_wt), target_ref)
        paths[rname] = ro_wt.resolve()
    return paths


def cleanup_readonly_worktrees(ro_paths: dict[str, Path], ops: dict[str, Any]) -> None:
    for rname, ro_wt in ro_paths.items():
        rpath = eco.resolve_repo_path(rname, ops["repos"][rname])
        git(rpath, "worktree", "remove", "--force", str(ro_wt), check=False)


def _sha256_file(path: Path) -> str:
    h = hashlib.sha256()
    with open(path, "rb") as fh:
        for chunk in iter(lambda: fh.read(65536), b""):
            h.update(chunk)
    return h.hexdigest()


def preserve_artifacts(state: Path, phase_id: str, wt: Path, artifacts: list[str]) -> Path | None:
    if not artifacts:
        return None
    dest_root = state / "artifacts" / phase_id
    dest_root.mkdir(parents=True, exist_ok=True)
    manifest_lines: list[str] = []
    for rel in artifacts:
        src = wt / rel
        if not src.exists():
            raise RuntimeError(f"[{phase_id}] Declared artifact is missing: {rel}")
        dst = dest_root / rel
        if dst.exists():
            shutil.rmtree(dst) if dst.is_dir() else dst.unlink()
        dst.parent.mkdir(parents=True, exist_ok=True)
        if src.is_dir():
            files = sorted(p for p in src.rglob("*") if p.is_file())
            if not files:
                raise RuntimeError(f"[{phase_id}] Declared artifact directory is empty: {rel}")
            shutil.copytree(src, dst)
            for f in sorted(p for p in dst.rglob("*") if p.is_file()):
                manifest_lines.append(f"{_sha256_file(f)}  {f.relative_to(dest_root).as_posix()}")
        else:
            shutil.copy2(src, dst)
            manifest_lines.append(f"{_sha256_file(dst)}  {dst.relative_to(dest_root).as_posix()}")
    manifest_lines.sort(key=lambda ln: ln.split("  ", 1)[1])
    (dest_root / "manifest.sha256").write_text("\n".join(manifest_lines) + "\n", encoding="utf-8")
    return dest_root


def verify_artifact_manifest(state: Path, phase_id: str) -> None:
    dest_root = state / "artifacts" / phase_id
    manifest = dest_root / "manifest.sha256"
    if not manifest.is_file():
        raise RuntimeError(f"Missing artifact manifest for dependency {phase_id}: {manifest}")
    lines = [ln.strip() for ln in manifest.read_text(encoding="utf-8").splitlines() if ln.strip()]
    if not lines:
        raise RuntimeError(f"Empty artifact manifest for dependency {phase_id}: {manifest}")
    for line in lines:
        parts = line.split("  ", 1)
        if len(parts) != 2:
            raise RuntimeError(f"Malformed line in {manifest}: {line!r}")
        expected_sha, rel = parts
        target = dest_root / rel
        if not target.is_file():
            raise RuntimeError(f"Missing artifact file for dependency {phase_id}: {target}")
        actual_sha = _sha256_file(target)
        if actual_sha != expected_sha:
            raise RuntimeError(
                f"Artifact SHA-256 mismatch for {phase_id}/{rel}: expected {expected_sha[:12]}, got {actual_sha[:12]}"
            )


def _extract_verdict_dict(obj: Any) -> dict[str, Any] | None:
    if (
        isinstance(obj, dict)
        and obj.get("verdict") in ("pass", "changes")
        and isinstance(obj.get("findings"), list)
    ):
        return obj
    if isinstance(obj, dict):
        for key in ("structured_output", "result", "response", "text", "output"):
            if key not in obj:
                continue
            val = obj[key]
            found = _extract_verdict_dict(val) if isinstance(val, dict) else (
                parse_review_verdict(val) if isinstance(val, str) else None
            )
            if found is not None:
                return found
    return None


def parse_review_verdict(log_text: str) -> dict[str, Any] | None:
    """Strictly parse the last JSON object containing `verdict` ('pass'|'changes') and `findings`."""
    decoder = json.JSONDecoder()
    last_obj: dict[str, Any] | None = None
    idx = 0
    length = len(log_text)
    while idx < length:
        brace = log_text.find("{", idx)
        if brace == -1:
            break
        try:
            obj, end = decoder.raw_decode(log_text, brace)
        except json.JSONDecodeError:
            idx = brace + 1
            continue
        found = _extract_verdict_dict(obj)
        if found is not None:
            last_obj = found
        idx = max(brace + 1, end)
    return last_obj


def merge_and_cleanup(repo_name: str, repo: Path, wt: Path, phase_id: str, integration_branch: str, candidate: str, cleanup: bool) -> str:
    branch = f"eco/{phase_id}"
    cur_branch = git(repo, "branch", "--show-current").stdout.strip()
    if cur_branch == integration_branch:
        git(repo, "merge", "--ff-only", candidate)
    else:
        current_int = git(repo, "rev-parse", integration_branch).stdout.strip()
        is_ff = git(repo, "merge-base", "--is-ancestor", current_int, candidate, check=False).returncode == 0
        if not is_ff:
            raise RuntimeError(f"[{repo_name}] Candidate {candidate[:12]} is not fast-forward from {integration_branch} ({current_int[:12]})")
        git(repo, "update-ref", f"refs/heads/{integration_branch}", candidate, current_int)

    if cleanup:
        git(repo, "worktree", "remove", "--force", str(wt), check=False)
        git(repo, "branch", "-D", branch, check=False)
    return git(repo, "rev-parse", integration_branch).stdout.strip()


def run_phase_sequence(
    state: Path,
    ops: dict[str, Any],
    start_phase: str,
    end_phase: str,
    engine_override: str | None = None,
    model_override: str | None = None,
    effort_override: str | None = None,
    planner_override: str | None = None,
    exec_model_override: str | None = None,
    max_attempts: int = 2,
    with_review: bool = False,
    cleanup: bool = True,
    resume: bool = False,
    dry_run: bool = False,
    accept_plan_change: bool = False,
) -> int:
    order: list[str] = list(ops["executionOrder"])
    start_idx = order.index(start_phase)
    end_idx = order.index(end_phase)
    eco.require(start_idx <= end_idx, f"Invalid range: {start_phase}..{end_phase}")
    selected = order[start_idx : end_idx + 1]

    if dry_run:
        schedule = []
        for pid in selected:
            ph = ops["phases"][pid]
            rcfg = ops["repos"][ph["repo"]]
            ex = ph["executor"]
            eff_engine = engine_override or ex["engine"]
            eff_model = model_override or ex["model"]
            eff_effort = effort_override or ex.get("effort", "high")
            eff_orch = resolve_orchestrator(
                eff_engine,
                eff_model,
                ex,
                ops,
                planner_override=planner_override,
                exec_model_override=exec_model_override,
            )
            repo_path = eco.resolve_repo_path(ph["repo"], rcfg)
            wt_root = (repo_path / rcfg.get("worktreeRoot", "../.wt")).resolve()
            entry: dict[str, Any] = {
                "phase": pid,
                "wave": ph["wave"],
                "repo": ph["repo"],
                "repoPath": str(repo_path),
                "worktree": str(wt_root / f"{ph['repo']}-eco-{pid}"),
                "readOnlyRepos": ph.get("readOnlyRepos", []),
                "integrationBranch": rcfg["integrationBranch"],
                "title": ph["title"],
                "dependsOn": ph["dependsOn"],
                "engine": eff_engine,
                "model": eff_model,
                "effort": eff_effort,
                "qaSuites": ph["qaSuites"],
                "artifacts": ph.get("artifacts", []),
                "vendorSyncAllowed": bool(ph.get("vendorSyncAllowed", False)),
                "vendorDeletions": ph.get("vendorDeletions", []),
            }
            if eff_orch is not None:
                entry["orchestrator"] = eff_orch
            schedule.append(entry)
        print(json.dumps({"dryRun": True, "count": len(schedule), "phases": schedule}, ensure_ascii=False, indent=2))
        return 0

    eco.verify_or_render(render=False)
    eco.init_state(state)
    pin_plan_digest(state, allow_mismatch=accept_plan_change)
    priv_key, pub_key = ensure_pipeline_signing_key(state)
    q = eco.EcoQueue.load(state, ops)

    for rname, rcfg in ops["repos"].items():
        resolved_ref = assert_base_ref(rname, rcfg)
        ensure_integration_branch(
            eco.resolve_repo_path(rname, rcfg),
            rcfg["integrationBranch"],
            resolved_ref,
            base_sha=rcfg.get("baseSha"),
        )

    for pid in selected:
        if q.phases[pid]["stage"] == "done":
            continue
        ph = ops["phases"][pid]
        repo_name = ph["repo"]
        repo_cfg = ops["repos"][repo_name]
        repo_path = eco.resolve_repo_path(repo_name, repo_cfg)
        wt_root = (repo_path / repo_cfg.get("worktreeRoot", "../.wt")).resolve()
        artifacts_root = state / "artifacts"
        extra_env: dict[str, str] = {
            "ECO_ARTIFACTS_DIR": str(artifacts_root),
            "ECO_SIGNING_KEY": str(priv_key),
            "ECO_SIGNING_PUB": str(pub_key),
        }

        ro_paths: dict[str, Path] = {}
        try:
            for dep in ph.get("dependsOn", []):
                if q.phases[dep]["stage"] != "done":
                    raise RuntimeError(f"Dependency {dep} is not done (stage={q.phases[dep]['stage']})")
                if ops["phases"][dep].get("artifacts"):
                    verify_artifact_manifest(state, dep)

            snap = w1.sample(state)
            if snap.get("mode") not in ("OK", "SERIAL"):
                eco.append_event(state, {"event": "pause", "phase": pid, "reason": f"Disk pressure: {snap.get('mode')}"})
                print(f"PAUSED before {pid}: disk mode {snap.get('mode')}")
                return 1

            ensure_compose_services(repo_name, repo_path, repo_cfg)

            st_phase = q.phases[pid]
            is_resuming = resume and bool(st_phase["base"])
            base_override = st_phase["base"] if is_resuming else None
            wt, base_sha = prepare_worktree(
                repo_name,
                repo_path,
                wt_root,
                pid,
                repo_cfg["integrationBranch"],
                base_override=base_override,
                state=state,
            )
            ro_paths = prepare_readonly_worktrees(pid, ph.get("readOnlyRepos", []), ops, wt_root)

            eco.append_event(
                state,
                {"event": "resume" if is_resuming else "start", "phase": pid, "repo": repo_name, "base": base_sha},
            )
            resume = False

            prev_notes = ""
            if ph.get("after"):
                prev_notes = q.phases[ph["after"]]["nextPhaseNotes"]

            note_text = st_phase["lastError"] if is_resuming else ""
            prior_attempts = st_phase["attempts"] if is_resuming else 0
            passed_gate: dict[str, Any] | None = None
            engine = engine_override or ph["executor"]["engine"]
            model = model_override or ph["executor"]["model"]
            effort = effort_override or ph["executor"].get("effort", "high")
            orchestrator = resolve_orchestrator(
                engine,
                model,
                ph["executor"],
                ops,
                planner_override=planner_override,
                exec_model_override=exec_model_override,
            )
            wt_head_res = git(wt, "rev-parse", "HEAD", check=False)
            wt_ahead = wt_head_res.returncode == 0 and wt_head_res.stdout.strip() != base_sha

            for offset in range(1, max_attempts + 1):
                attempt_num = prior_attempts + offset
                use_repair = (
                    offset > 1
                    or (is_resuming and (bool(note_text) or st_phase["stage"] in ("paused", "failed") or wt_ahead))
                )
                role = "repair" if use_repair else "executor"
                handoff_path = state / pid / f"attempt-{attempt_num}" / "handoff.json"
                handoff_path.parent.mkdir(parents=True, exist_ok=True)
                launch_meta = eco_agents.launch(
                    state=state,
                    phase_id=pid,
                    role=role,
                    tree=wt,
                    base_sha=base_sha,
                    handoff_path=handoff_path,
                    ops=ops,
                    engine=engine,
                    model=model,
                    effort=effort,
                    prev_notes=prev_notes,
                    note_text=note_text,
                    timeout_seconds=ph.get("timeoutSeconds", 3600),
                    read_only_paths=ro_paths,
                    artifacts_dir=artifacts_root,
                    orchestrator=orchestrator,
                    extra_env=extra_env,
                )
                agent_rc = int(launch_meta.get("exitCode", 0))
                if agent_rc != 0:
                    err_detail = launch_meta.get("error") or f"Agent exited with code {agent_rc} (log: {launch_meta.get('log', '')})"
                    note_text = err_detail
                    eco.append_event(state, {"event": "gate_fail", "phase": pid, "attempt": attempt_num, "error": note_text})
                    if offset < max_attempts:
                        eco.append_event(state, {"event": "repair", "phase": pid, "attempt": attempt_num + 1, "note": note_text})
                    continue

                gate = eco.run_gate(
                    state,
                    pid,
                    wt,
                    base_sha,
                    handoff_path,
                    ops,
                    run_acceptance=True,
                    extra_env=extra_env,
                )
                if gate["ok"]:
                    passed_gate = gate
                    break
                note_text = "\n".join(gate["errors"])
                eco.append_event(state, {"event": "gate_fail", "phase": pid, "attempt": attempt_num, "error": note_text})
                if offset < max_attempts:
                    eco.append_event(state, {"event": "repair", "phase": pid, "attempt": attempt_num + 1, "note": note_text})

            if passed_gate is None:
                diag = eco_agents.launch(
                    state=state,
                    phase_id=pid,
                    role="diagnose",
                    tree=wt,
                    base_sha=base_sha,
                    handoff_path=state / pid / "diagnose.json",
                    ops=ops,
                    engine=ops["diagnoseAgent"]["engine"],
                    model=ops["diagnoseAgent"]["model"],
                    effort=ops["diagnoseAgent"].get("effort", "high"),
                    note_text=note_text,
                    timeout_seconds=600,
                    read_only_paths=ro_paths,
                    artifacts_dir=artifacts_root,
                    extra_env=extra_env,
                )
                eco.append_event(state, {"event": "diagnose", "phase": pid, "summary": diag.get("log", "")})
                eco.append_event(state, {"event": "pause", "phase": pid, "reason": f"{pid} exhausted {max_attempts} attempts: {note_text}"})
                print(f"PAUSED on {pid}. Resume with: python3 plan/supervisor-kit/eco_runner.py --from {pid} --to {end_phase} --resume")
                return 1

            if with_review:
                rev = eco_agents.launch(
                    state=state,
                    phase_id=pid,
                    role="review",
                    tree=wt,
                    base_sha=base_sha,
                    handoff_path=Path(passed_gate["handoff"]),
                    ops=ops,
                    engine=ops["reviewAgent"]["engine"],
                    model=ops["reviewAgent"]["model"],
                    effort=ops["reviewAgent"].get("effort", "high"),
                    timeout_seconds=900,
                    read_only_paths=ro_paths,
                    artifacts_dir=artifacts_root,
                    extra_env=extra_env,
                )
                log_path = Path(rev["log"])
                log_text = log_path.read_text(encoding="utf-8") if log_path.is_file() else ""
                verdict_obj = parse_review_verdict(log_text) if int(rev.get("exitCode", 1)) == 0 else None
                if verdict_obj is None or verdict_obj.get("verdict") != "pass":
                    findings_json = ""
                    if verdict_obj is not None:
                        findings_json = eco_agents._truncate_utf8(
                            json.dumps(verdict_obj.get("findings", []), ensure_ascii=False, separators=(",", ":")),
                            eco_agents.MAX_NOTE_BYTES,
                        )
                    reason = f"review did not pass (exit={rev.get('exitCode')}, log={rev.get('log')})"
                    if findings_json:
                        reason = f"{reason}\nfindings={findings_json}"
                    eco.append_event(state, {"event": "pause", "phase": pid, "reason": reason})
                    return 1

            preserve_artifacts(state, pid, wt, ph.get("artifacts", []))
            eco.append_event(
                state,
                {
                    "event": "gate_pass",
                    "phase": pid,
                    "candidate": passed_gate["candidate"],
                    "handoff": passed_gate["handoff"],
                    "handoffSha256": passed_gate["handoffSha256"],
                    "nextPhaseNotes": passed_gate["nextPhaseNotes"],
                },
            )
            merge_and_cleanup(repo_name, repo_path, wt, pid, repo_cfg["integrationBranch"], passed_gate["candidate"], cleanup=cleanup)
            eco.append_event(state, {"event": "finish", "phase": pid})
            q = eco.EcoQueue.load(state, ops)
        except Exception as exc:
            eco.append_event(state, {"event": "pause", "phase": pid, "reason": repr(exc)[:2000]})
            print(f"PAUSED on {pid}: {exc}", file=sys.stderr)
            return 1
        finally:
            if cleanup and ro_paths:
                cleanup_readonly_worktrees(ro_paths, ops)

    if q.next_phase() is None:
        eco.append_event(state, {"event": "complete"})
    return 0


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Run FlexCMS + FlexCRM unification phases (P01-P14)")
    parser.add_argument("--state", default=str(eco.DEFAULT_STATE))
    parser.add_argument("--from", dest="start_phase", default="P01")
    parser.add_argument("--to", dest="end_phase", default="P14")
    parser.add_argument("--engine", default=None)
    parser.add_argument("--model", default=None)
    parser.add_argument("--effort", default=None)
    parser.add_argument("--planner", default=None, help="Orchestrator planner model display name")
    parser.add_argument("--exec-model", default=None, help="Orchestrator executor model display name")
    parser.add_argument("--max-attempts", type=int, default=2)
    parser.add_argument("--with-review", action="store_true")
    parser.add_argument("--no-cleanup", action="store_true")
    parser.add_argument("--resume", action="store_true")
    parser.add_argument("--dry-run", action="store_true")
    parser.add_argument("--accept-plan-change", action="store_true")
    args = parser.parse_args(argv)
    _, ops = eco.load_specs()
    return run_phase_sequence(
        state=Path(args.state),
        ops=ops,
        start_phase=args.start_phase,
        end_phase=args.end_phase,
        engine_override=args.engine,
        model_override=args.model,
        effort_override=args.effort,
        planner_override=args.planner,
        exec_model_override=args.exec_model,
        max_attempts=args.max_attempts,
        with_review=args.with_review,
        cleanup=not args.no_cleanup,
        resume=args.resume,
        dry_run=args.dry_run,
        accept_plan_change=args.accept_plan_change,
    )


if __name__ == "__main__":
    sys.exit(main())
