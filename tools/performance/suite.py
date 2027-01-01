#!/usr/bin/env python3
"""Measure a fixed allowlist of complete PHPUnit journeys in clean Git snapshots."""
import argparse
import fcntl
import hashlib
import json
import math
import os
import platform
import re
import secrets
import shutil
import subprocess
import sys
import tarfile
import tempfile
import xml.etree.ElementTree as ET
from datetime import datetime, timezone
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[1]
QA = ROOT / "scripts/run-qa.sh"
IMAGE = "flexcms-t01:p1"
# Exact selectors only. Each invocation gets its own PHP process and real fixture setup.
CASES = {
    "admin": ("Site/SiteRequestContext", "staff_pages_list_enforces_packman_and_azguard_site_grants"),
    "login": ("Site/SiteRequestContext", "admin_login_and_guest_redirect_and_unknown_host"),
    "admin-search": ("Filament/GlobalSearchHardening", "resource_global_search_escapes_like_wildcards_on_postgresql"),
    "rights": ("Access/AssembledAuthorization", "site_owner_role_opens_all_module_checks_idempotently_and_respects_site_and_active_flag"),
    "operation": ("Operations/AssembledOperationParity", "http_mcp_and_cli_share_result_denial_and_audit_parity"),
    "discovery": ("Operations/AssembledOperationParity", "discovery_and_snapshot_cover_the_same_installed_contracts_as_dispatch"),
    "mcp": ("Tools/AssembledMcpHttpAuth", "valid_bearer_token_lists_tools_ignores_spoofed_header_and_enforces_ai_policy"),
    "approval": ("Tools/AssembledApprovalBatchExecution", "approved_mcp_release_executes_once_hashes_token_and_enforces_edge_cases"),
    "draft": ("Content/DraftRoundTrip", "preserves_unknown_fields_null_false_zero_empty_list_and_cas_replay"),
    "authoring": ("Publication/AuthoringAndReleaseJourney", "j02_draft_revision_release_routes_and_negative_controls"),
    "publication": ("Publication/AssembledPublishRelease", "prepare_publish_replay_conflict_and_stale_head"),
    "rollback": ("Publication/AssembledPublishRelease", "rollback_creates_release_3_and_restores_v1_content"),
    "recovery": ("System/AssembledRecoveryOwners", "replay_revokes_only_the_target_installation_and_site_even_when_the_slot_is_reused"),
    "outbox": ("Core/AssembledOutboxDelivery", "publishing_page_warms_cache_and_indexes_search_via_events_worker"),
    "fanout": ("Core/AssembledOutboxDelivery", "multi_consumer_fanout_retries_only_failed_consumer_inside_event_context"),
    "relay": ("Core/ClassicOutboxPg17", "sql_outbox_append_relay_lease_and_mark_published_round_trip"),
    "import": ("Bundle/AssembledBundleImport", "mid_run_failure_preserves_checkpoint_and_rejects_mismatched_bundle_on_resume"),
    "search": ("Core/SearchAndSettingsIndexPlanPg17", "search_gin_and_nulls_last_btree_indexes_are_used_by_pg17_planner"),
    "settings": ("Core/SearchAndSettingsIndexPlanPg17", "sys_settings_autoload_and_get_use_lookup_indexes"),
    "media": ("Media/MediaFocalCropAndCache", "focal_point_change_alters_spec_hash_and_alias_is_not_immutable"),
    "media-gc": ("Media/MediaGcFiveStage", "five_stage_gc_protects_used_asset_and_sweeps_unreferenced_asset"),
    "media-revoke": ("Media/MediaIsolationAndRevoke", "shared_sha256_dedup_site_isolated_revoke_and_pitr_replay"),
    "render": ("Render/RenderZeroJsZeroScan", "j04_article_and_24_cards_render_with_zero_js_and_zero_catalog_scans"),
    "themes": ("Render/BlockReleaseCommand", "default_themes_compile_and_published_page_renders"),
    "seo": ("Seo/SeoRevisionIsolation", "j03_seo_revision_isolation_non_cms_slots_redirects_and_authorization"),
    "forms": ("Forms/FormIdempotencyAndRetention", "idempotency_notification_hmac_webhook_and_retention_pruning"),
    "webhooks": ("Core/WebhooksHardeningPg17", "retention_prunes_past_first_100_tombstones_and_start_sending_extends_lease"),
    "chat": ("Chat/ChatStandalone", "chat_migrates_boots_and_binds_spaces_without_site_tables"),
    "extensions": ("Extensions/AssembledExtensionWorker", "worker_takes_signed_package_from_requested_to_enabled_and_read_grant_allows_render"),
    "modules": ("Modules/AssembledModuleState", "disabling_extension_blocks_routes_operations_and_event_consumers_on_next_request"),
    "octane": ("Core/AssembledOctaneState", "octane_lifecycle_boundary_resets_registered_singletons_and_drops_scoped_site_capabilities"),
    "batch": ("Performance/QueryBudget", "batched_order_item_loading_scales_in_constant_sql_queries"),
}
BASES = {
    "AssembledAppTestCase": "tests/Support/AssembledAppTestCase.php",
    "MediaTestCase": "tests/Feature/Media/MediaTestCase.php",
    "PublicationTestCase": "tests/Feature/Publication/PublicationTestCase.php",
}
METRICS = ("wall_ms", "cpu_ms", "php_peak_bytes", "rss_peak_bytes")
QUANTILES = (50, 95, 99)


def command(directory, *args, timeout=60):
    try:
        process = subprocess.run(args, cwd=directory, stdout=subprocess.PIPE,
                                 stderr=subprocess.STDOUT, timeout=timeout, text=True,
                                 errors="replace", env={**os.environ, "FLEXCMS_QA_IMAGE": IMAGE})
    except subprocess.TimeoutExpired as exc:
        raise RuntimeError(f"Timeout after {timeout}s: {args[0]}") from exc
    if process.returncode:
        output = process.stdout.strip()
        detail = output if len(output) <= 1800 else output[:1200] + "\n…\n" + output[-600:]
        raise RuntimeError(f"exit {process.returncode}: {detail}")
    return process.stdout.strip()


def qa(directory, *args, timeout=60):
    return command(directory, QA, "exec", "timeout", "-k", "5", str(timeout),
                   "env", "PGCONNECT_TIMEOUT=3", "PGOPTIONS=-c lock_timeout=5000 -c statement_timeout=30000",
                   *args, timeout=timeout + 20)


def sha(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def snapshot(ref, dest):
    commit = command(ROOT, "git", "rev-parse", "--verify", "--end-of-options", ref + "^{commit}")
    dest.mkdir()
    with tempfile.TemporaryFile() as archive:
        subprocess.run(["git", "archive", "--format=tar", commit], cwd=ROOT, stdout=archive,
                       timeout=60, check=True)
        archive.seek(0)
        with tarfile.open(fileobj=archive) as source:
            source.extractall(dest, filter="data")
    return commit


def plan(directory, names, prefix):
    """Adapt only schema identifiers inside exported test fixtures, before any test runs."""
    workloads, fixtures, clusters = {}, set(), set()
    for name in names:
        stem, method = CASES[name]
        path = f"tests/Feature/{stem}Test.php"
        method = "test_" + method
        row = workloads[name] = dict(file=path, method=method, status="pending", samples=[])
        file = directory / path
        if not file.is_file() or not re.search(r"public function " + method + r"\(", file.read_text()):
            row.update(status="skipped", reason="Selector absent in this revision")
            continue
        parent = re.search(r"class \w+ extends (\w+)", file.read_text())
        if not parent or parent[1] not in (*BASES, "TestCase"):
            raise RuntimeError(f"Unrecognized test harness in {path}")
        sources = [file]
        if parent[1] in BASES:
            sources.append(directory / BASES[parent[1]])
        # Include directly imported test helpers, especially CompilesCmsBlocks during setup.
        for source in list(sources):
            for name in re.findall(r"^use Tests\\Support\\(\w+);", source.read_text(), re.M):
                helper = directory / "tests/Support" / (name + ".php")
                if helper.is_file() and helper not in sources:
                    sources.append(helper)
        row["fixture_sha256"] = hashlib.sha256("".join(sha(p) for p in sources).encode()).hexdigest()
        fixtures.update(sources)

    for file in fixtures:
        code = file.read_text()
        if re.search(r"(?:CREATE|ALTER|DROP)\s+(?:DATABASE|ROLE|USER)\b", code, re.I):
            raise RuntimeError(f"Unsafe test fixture: {file.name}")
        if "CREATE SCHEMA" not in code:
            if "DROP SCHEMA" in code or file.name == "AssembledAppTestCase.php":
                raise RuntimeError(f"Unrecognized schema lifecycle: {file.name}")
            continue
        cluster = "control" if "$this->controlSchema" in code else "app"
        clusters.add(cluster)
        schema = f"{prefix}_{cluster}"
        if file.name == "AssembledAppTestCase.php":
            pattern = r"(const string SCHEMA = )'assembled_app_test'"
        else:
            pattern = r"(\$this->(?:schema|schemaName|controlSchema) = )'\w+'\.bin2hex\(random_bytes\(4\)\)"
        changed, count = re.subn(pattern, rf"\g<1>'{schema}'", code)
        if count != 1 or code.count("CREATE SCHEMA") != 1 or "assembled_app_test" in changed:
            raise RuntimeError(f"Unrecognized schema allocation: {file.name}")
        file.write_text(changed)
    return workloads, sorted(clusters)


def database(directory, prefix, action, clusters):
    return json.loads(qa(directory, "php", ".suite/database.php", prefix, action, *clusters))


def prepare(directory, run, args):
    run["commit"] = snapshot(run["ref"], directory)
    run["composer_lock_sha256"] = sha(directory / "composer.lock")
    run["bytes"] = {
        group: sum(file.stat().st_size for file in (directory / group).rglob("*")
                   if not file.is_symlink() and file.is_file())
        for group in ("app", "core", "packages", "extra/vendors", "studio", "themes", "config")
    }
    run["workloads"], clusters = plan(directory, args.workloads, run["schema_prefix"])
    if all(w["status"] == "skipped" for w in run["workloads"].values()):
        return
    shutil.copytree(HERE / "suite", directory / ".suite")
    if (ROOT / "vendor/composer/installed.json").is_file():
        shutil.copytree(ROOT / "vendor", directory / "vendor", symlinks=True)
    qa(directory, "env", f"COMPOSER_DISABLE_NETWORK={int(not args.allow_downloads)}",
       "composer", "install", "--no-interaction", "--prefer-dist", "--no-progress",
       "--no-plugins", "--no-scripts", timeout=180)
    qa(directory, "php", "artisan", "modules:compile")
    run["bytes"]["module_registry"] = (directory / "bootstrap/cache/modules.php").stat().st_size
    run["runtime"] = database(directory, run["schema_prefix"], "check", clusters)
    run["clusters"] = clusters


def sample(directory, row):
    folder = directory / ".suite"
    for filename in ("junit.xml", "metrics.json"):
        (folder / filename).unlink(missing_ok=True)
    qa(directory, "php", "-d", "auto_prepend_file=/repo/.suite/probe.php", "vendor/bin/phpunit",
       "--do-not-cache-result", "--colors=never", "--log-junit", ".suite/junit.xml",
       "--filter", "/::" + row["method"] + "$/", row["file"])
    tests = ET.parse(folder / "junit.xml").findall(".//testcase")
    if len(tests) != 1 or tests[0].get("name") != row["method"]:
        raise RuntimeError("Expected exactly one matching JUnit testcase")
    test = tests[0]
    if test.find("skipped") is not None:
        row.update(status="skipped", reason="PHPUnit skipped the selected test")
        return
    assertions = int(test.get("assertions", "0"))
    if assertions <= 0 or test.find("failure") is not None or test.find("error") is not None:
        raise RuntimeError("No successful assertions in JUnit output")
    if row.setdefault("assertions", assertions) != assertions:
        raise RuntimeError("Assertion count changed across runs")
    data = json.loads((folder / "metrics.json").read_text())
    if not all(isinstance(data.get(m), (int, float)) and math.isfinite(data[m]) and data[m] > 0
               for m in METRICS):
        raise RuntimeError("Missing or invalid process counters")
    return data


def distribution(values):
    ordered = sorted(values)
    return {f"p{q}": ordered[math.ceil(q * len(ordered) / 100) - 1] for q in QUANTILES}


def measure(directories, runs, args):
    for name in args.workloads:
        print(f"Measuring {name}", file=sys.stderr, flush=True)
        for index in range(args.warmups + args.samples):
            order = reversed(runs) if index % 2 else runs
            for side in order:
                row = runs[side]["workloads"][name]
                if row["status"] != "pending":
                    continue
                try:
                    data = sample(directories[side], row)
                    if data is not None and index >= args.warmups:
                        row["samples"].append(data)
                except (OSError, ValueError, RuntimeError, ET.ParseError) as exc:
                    row.update(status="error", reason=f"iteration {index + 1}: {exc}")
        for run in runs.values():
            row = run["workloads"][name]
            if row["status"] == "pending":
                if len(row["samples"]) != args.samples:
                    row.update(status="error", reason="Missing measurements")
                    continue
                row["summary"] = {m: distribution([s[m] for s in row["samples"]]) for m in METRICS}
                row["status"] = "ok"


def delta(before, after):
    return {"absolute": after - before, "percent": 100 * (after - before) / before if before else None}


def compare(runs, limit):
    base, candidate = runs["base"], runs["candidate"]
    differences = {}
    for name, old in base["workloads"].items():
        new = candidate["workloads"][name]
        if old["status"] != "ok" or new["status"] != "ok":
            differences[name] = {"status": "incomplete"}
            continue
        metrics = {
            metric: {q: delta(value, new["summary"][metric][q]) for q, value in values.items()}
            for metric, values in old["summary"].items()
        }
        over = limit is not None and metrics["wall_ms"]["p50"]["percent"] > limit
        status = "regression" if over else "ok"
        if old["fixture_sha256"] != new["fixture_sha256"] or old["assertions"] != new["assertions"]:
            status = "fixture_changed"
        differences[name] = {"status": status, "metrics": metrics}
    return {
        "workloads": differences,
        "bytes": {k: delta(v, candidate["bytes"][k]) for k, v in base["bytes"].items()
                  if k in candidate["bytes"]},
    }


def render(report):
    print("PHPUnit process including fixtures. Nearest-rank p50 / p95 / p99.")
    print("Wall and CPU in ms, peak memory in MiB.")
    if report["samples"] < 100:
        print("Fewer than 100 samples. p99 is the sample maximum.")
    if report["status"] == "fixture_changed":
        print("Fixture changes flagged below. Treat those deltas as descriptive only.")
    comparison = report.get("comparison", {})
    for side, run in report["runs"].items():
        print(f"\n{side} {run['ref']} {run.get('commit', '')}")
        if "bytes" in run:
            print("Bytes", "  ".join(f"{k}={v}" for k, v in run["bytes"].items()))
        print(f"{'workload':17s} {'n':>3s} {'wall':>23s} {'cpu':>23s} {'PHP':>20s} {'RSS':>20s}  Δ wall")
        for name, row in run.get("workloads", {}).items():
            print(f"{name:17s} {len(row['samples']):3d}", end=" ")
            if row["status"] != "ok":
                print(row["status"], row.get("reason", ""))
                continue
            for metric in METRICS:
                scale = 1024**2 if metric.endswith("bytes") else 1
                values = "/".join(f"{x/scale:.1f}" for x in row["summary"][metric].values())
                print(values.rjust(20 if scale > 1 else 23), end=" ")
            if side == "candidate" and comparison:
                change = comparison["workloads"][name]
                if "metrics" in change:
                    print(" ".join(f"{v['percent']:+.1f}%" for v in change["metrics"]["wall_ms"].values()), end=" ")
                print(change["status"], end="")
            print()
    if comparison:
        print("Δ bytes", "  ".join(f"{k}={v['absolute']:+d}" for k, v in comparison["bytes"].items()))
    for message in report["errors"]:
        print("ERROR", message, file=sys.stderr)
    print("Result", report["status"])


def arguments():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--base", help="trusted local Git revision for paired comparison")
    parser.add_argument("--candidate", default="HEAD", help="trusted local Git revision (default HEAD)")
    parser.add_argument("--samples", type=int, default=5)
    parser.add_argument("--warmups", type=int, default=1)
    parser.add_argument("--workloads", default=",".join(CASES), help="comma-separated names, default all")
    parser.add_argument("--list", action="store_true", help="list available methods and exit")
    parser.add_argument("--allow-downloads", action="store_true", help="allow missing locked Composer packages")
    parser.add_argument("--fail-on-regression", type=float, metavar="PERCENT",
                        help="fail if any comparable p50 wall time increases by more than PERCENT")
    parser.add_argument("--json", type=Path, default=Path("build/performance/suite.json"))
    args = parser.parse_args()
    if args.list:
        for name, (path, method) in CASES.items():
            print(f"{name:17} tests/Feature/{path}Test.php::test_{method}")
        parser.exit()
    args.workloads = args.workloads.split(",")
    if len(set(args.workloads)) != len(args.workloads) or not set(args.workloads) <= CASES.keys():
        parser.error("Choose unique workload names from --list")
    if not 1 <= args.samples <= 200 or not 0 <= args.warmups <= 10:
        parser.error("Use 1..200 samples and 0..10 warmups")
    if len(args.workloads) * (1 + bool(args.base)) * (args.samples + args.warmups) > 2000:
        parser.error("At most 2000 total PHPUnit processes per invocation")
    if args.fail_on_regression is not None:
        if not args.base or args.samples < 5 or not 0 <= args.fail_on_regression <= 1000:
            parser.error("Regression check requires --base, >=5 samples and a threshold in [0, 1000]")
    if args.json.suffix.lower() != ".json":
        parser.error("Select a .json output file")
    output = args.json.resolve()
    if output.is_relative_to(ROOT):
        relative = output.relative_to(ROOT)
        if output.is_relative_to(ROOT / "extra/vendors") or command(ROOT, "git", "ls-files", "--", str(relative)):
            parser.error("Refusing to overwrite tracked code or vendored snapshots")
    return args


def main():
    args = arguments()
    refs = {"candidate": args.candidate}
    if args.base:
        refs = {"base": args.base, **refs}
    runs = {side: {"ref": ref, "schema_prefix": "perf_" + secrets.token_hex(12)} for side, ref in refs.items()}
    report = {
        "format": 1, "started_utc": datetime.now(timezone.utc).isoformat(),
        "host": {"platform": platform.platform(), "cpus": os.cpu_count(), "python": platform.python_version()},
        "qa_image": IMAGE, "qa_script_sha256": sha(QA), "runner_sha256": sha(Path(__file__)),
        "probe_sha256": sha(HERE / "suite/probe.php"), "database_sha256": sha(HERE / "suite/database.php"),
        "allow_downloads": args.allow_downloads, "vendor_seed": (ROOT / "vendor/composer/installed.json").is_file(),
        "samples": args.samples, "warmups": args.warmups,
        "p50_wall_regression_limit_percent": args.fail_on_regression,
        "workloads": args.workloads, "runs": runs, "errors": [],
    }
    errors = report["errors"]
    # Share the QA runner's lock across worktrees. PostgreSQL extensions belong to
    # a database even when their objects are installed in different test schemas.
    lock = Path.home() / ".cache/flexcms-test-pg.lock"
    lock.parent.mkdir(exist_ok=True)
    with lock.open("a") as guard, tempfile.TemporaryDirectory(prefix="flexcms-suite-") as root:
        fcntl.flock(guard, fcntl.LOCK_EX)
        directories = {side: Path(root) / side for side in runs}
        try:
            for side, run in runs.items():
                print("Preparing", side, run["ref"], file=sys.stderr, flush=True)
                prepare(directories[side], run, args)
            measure(directories, runs, args)
            if args.base:
                report["comparison"] = compare(runs, args.fail_on_regression)
        except (RuntimeError, ValueError, OSError, subprocess.SubprocessError, tarfile.TarError) as exc:
            errors.append(str(exc))
        finally:
            for side, run in runs.items():
                if "clusters" in run:
                    try:
                        cleanup = database(directories[side], run["schema_prefix"], "cleanup", run["clusters"])
                        if "recovered" in cleanup:
                            errors.append(f"{side}: recovered leftover test schemas {cleanup['recovered']}")
                    except (RuntimeError, ValueError, OSError) as exc:
                        errors.append(f"{side} cleanup failed: {exc}")
    statuses = {w["status"] for run in runs.values() for w in run.get("workloads", {}).values()}
    changes = {w["status"] for w in report.get("comparison", {}).get("workloads", {}).values()}
    if errors or "error" in statuses:
        report["status"] = "error"
    elif statuses != {"ok"} or ("fixture_changed" in changes and args.fail_on_regression is not None):
        report["status"] = "incomplete"
    elif "regression" in changes:
        report["status"] = "regression"
    elif "fixture_changed" in changes:
        report["status"] = "fixture_changed"
    else:
        report["status"] = "ok"
    report["finished_utc"] = datetime.now(timezone.utc).isoformat()
    render(report)
    args.json.parent.mkdir(parents=True, exist_ok=True)
    with tempfile.NamedTemporaryFile("w", dir=args.json.parent, delete=False) as out:
        json.dump(report, out, indent=2, allow_nan=False)
        out.write("\n")
    os.replace(out.name, args.json)
    print("JSON", args.json)
    return int(report["status"] not in ("ok", "fixture_changed"))


if __name__ == "__main__":
    sys.exit(main())
