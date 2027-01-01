"""Offline checks for the host runner. Run with python3 -B tools/performance/suite_test.py."""
import contextlib
import io
import tempfile
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import patch

import suite


class SuiteTest(unittest.TestCase):
    def test_nearest_rank_and_signed_deltas(self):
        self.assertEqual(suite.distribution(range(100, 0, -1)), dict(p50=50, p95=95, p99=99))
        self.assertEqual(suite.distribution([7]), dict(p50=7, p95=7, p99=7))
        self.assertEqual(suite.delta(40, 30), dict(absolute=-10, percent=-25))
        self.assertIsNone(suite.delta(0, 1)["percent"])

    def test_pairs_alternate_warmups_are_excluded_and_failures_are_visible(self):
        runs = {side: {"workloads": {"draft": dict(status="pending", samples=[])}}
                for side in ("base", "candidate")}
        args = SimpleNamespace(workloads=["draft"], warmups=1, samples=2)
        samples = [{key: value for key in suite.METRICS} for value in (91, 92, 3, 4, 5)]
        with patch.object(suite, "sample", side_effect=[*samples, RuntimeError("failed")]) as callback:
            suite.measure({"base": "A", "candidate": "B"}, runs, args)
        self.assertEqual([call.args[0] for call in callback.call_args_list], list("ABBAAB"))
        base, candidate = [r["workloads"]["draft"] for r in runs.values()]
        self.assertEqual(base["summary"]["wall_ms"]["p50"], 4)
        self.assertEqual(candidate["status"], "error")
        self.assertNotIn("summary", candidate)

    def test_regression_and_incomparable_fixtures(self):
        runs = {}
        for side, value in (("base", 10), ("candidate", 12)):
            row = dict(status="ok", fixture_sha256="same", assertions=5,
                       summary={"wall_ms": suite.distribution([value])})
            runs[side] = {"workloads": {"search": row}, "bytes": {"core": 10}}
        self.assertEqual(suite.compare(runs, 20)["workloads"]["search"]["status"], "ok")
        self.assertEqual(suite.compare(runs, 19)["workloads"]["search"]["status"], "regression")
        row["fixture_sha256"] = "changed"
        self.assertEqual(suite.compare(runs, 19)["workloads"]["search"]["status"], "fixture_changed")
        row["status"] = "skipped"
        self.assertEqual(suite.compare(runs, 19)["workloads"]["search"], dict(status="incomplete"))

    def test_missing_selectors_and_isolated_assembled_fixture(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            stem, method = suite.CASES["admin"]
            test = root / f"tests/Feature/{stem}Test.php"
            test.parent.mkdir(parents=True)
            test.write_text(f"class T extends AssembledAppTestCase {{ public function test_{method}() {{}} }}")
            fixture = root / suite.BASES["AssembledAppTestCase"]
            fixture.parent.mkdir()
            fixture.write_text("const string SCHEMA = 'assembled_app_test'; CREATE SCHEMA")
            rows, clusters = suite.plan(root, ["admin", "draft"], "perf_abc")
            self.assertEqual(clusters, ["app"])
            self.assertEqual(rows["draft"]["status"], "skipped")
            self.assertIn("'perf_abc_app'", fixture.read_text())
            self.assertNotIn("assembled_app_test", fixture.read_text())
            with self.assertRaisesRegex(RuntimeError, "Unrecognized schema"):
                suite.plan(root, ["admin"], "perf_other")

    def test_imported_fixture_changes_exclude_the_timing_pair(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            stem, method = suite.CASES["admin"]
            test = root / f"tests/Feature/{stem}Test.php"
            test.parent.mkdir(parents=True)
            test.write_text("use Tests\\Support\\CompilesCmsBlocks;\n"
                            f"class T extends TestCase {{ public function test_{method}() {{}} }}")
            helper = root / "tests/Support/CompilesCmsBlocks.php"
            helper.parent.mkdir()
            helper.write_text("first setup")
            before, _ = suite.plan(root, ["admin"], "perf_a")
            helper.write_text("different work")
            after, _ = suite.plan(root, ["admin"], "perf_b")
            self.assertNotEqual(before["admin"]["fixture_sha256"], after["admin"]["fixture_sha256"])

    def test_junit_must_confirm_exactly_one_successful_test(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            probe = root / ".suite"
            probe.mkdir()
            row = dict(method="test_one", file="file.php", status="pending")

            def simulate(*args):
                (probe / "junit.xml").write_text(f"<testsuite>{output}</testsuite>")

            with patch.object(suite, "qa", side_effect=simulate):
                output = '<testcase name="test_one"><skipped/></testcase>'
                self.assertIsNone(suite.sample(root, row))
                self.assertEqual(row["status"], "skipped")
                for output in ("", output * 2, '<testcase name="other"/>',
                               '<testcase name="test_one" assertions="0"/>',
                               '<testcase name="test_one" assertions="1"><failure/></testcase>'):
                    with self.assertRaises(RuntimeError):
                        suite.sample(root, row)

    def test_cli_rejects_invalid_limits_or_unsafe_targets_before_running(self):
        invalid = (
            "--samples 0", "--samples 201", "--warmups -1", "--samples 200",
            "--workloads search,search", "--workloads bogus", f"--json {suite.ROOT}/composer.json",
            "--fail-on-regression 20", "--base HEAD --fail-on-regression nan",
        )
        for options in invalid:
            with self.subTest(options=options), patch("sys.argv", ["suite", *options.split()]):
                with contextlib.redirect_stderr(io.StringIO()), self.assertRaises(SystemExit) as exc:
                    suite.arguments()
                self.assertEqual(exc.exception.code, 2)


if __name__ == "__main__":
    unittest.main()
