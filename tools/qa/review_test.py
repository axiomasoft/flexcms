"""Contract tests for the mandatory CI evidence."""
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import textwrap
import unittest
from xml.etree import ElementTree

import review


class EvidenceTest(unittest.TestCase):
    def test_a_missing_skipped_or_empty_result_cannot_prove_execution(self):
        with tempfile.TemporaryDirectory() as root:
            path = Path(root) / 'cms.xml'
            with self.assertRaises(FileNotFoundError):
                review.check_tests(path, set(), set())
            suite = ElementTree.Element('testsuite')
            expected = {Path('tests/RunTest.php')}
            for key in sorted(review.REQUIRED):
                owner, name = key.split('::')
                case = ElementTree.SubElement(suite, 'testcase', name=name, classname=owner,
                                             file='/repo/tests/RunTest.php', assertions='1')
            ElementTree.SubElement(case, 'system-out').text = 'Built editions/platform-core'
            tree = ElementTree.ElementTree(suite)
            tree.write(path)
            review.check_tests(path, expected, review.REQUIRED)
            with self.assertRaisesRegex(ValueError, 'AbsentTest'):
                review.check_tests(path, expected | {Path('tests/AbsentTest.php')}, review.REQUIRED)
            for reason in ('skipped', 'failure', 'error'):
                child = ElementTree.SubElement(case, reason)
                tree.write(path)
                with self.assertRaisesRegex(ValueError, case.attrib['name']):
                    review.check_tests(path, expected, review.REQUIRED)
                case.remove(child)
            for attr, value in [('classname', 'Other'), ('assertions', '0')]:
                old = case.attrib[attr]
                case.set(attr, value)
                tree.write(path)
                with self.assertRaisesRegex(ValueError, case.attrib['name']):
                    review.check_tests(path, expected, review.REQUIRED)
                case.set(attr, old)
            suite.remove(case)
            tree.write(path)
            with self.assertRaisesRegex(ValueError, case.attrib['name']):
                review.check_tests(path, expected, review.REQUIRED)

    def test_summary_shows_a_cheaper_entry_and_costlier_chain(self):
        def row(cc, calls):
            return dict(cc=cc, calls=calls, params=1, public=True, depth=1, loc=2)

        changes = {'run': {'before': row(2, 0), 'after': row(1, 1)},
                   'step': {'before': None, 'after': row(2, 1)}}
        refs = dict(base='a', tested='b')
        report = dict(revisions=refs, schema=1, summary={'files': 1}, packages={'app': {}},
                      analyzer=['tool'], files=['M app/Run.php'], review={'calls': {'app/Run.php': 2}, 'methods': changes},
                      delta={'summary': {'complexity': 1}}, changes={'methods': changes})
        summary = '\n'.join(review.summary(report, refs))
        self.assertIn('complexity +1', summary)
        self.assertIn('run  2 /', summary)
        self.assertIn('step  ∅ → 2', summary)
        self.assertIn('| После | 2 | 2 | 3 | 2 |', summary)
        with self.assertRaisesRegex(ValueError, 'different revision'):
            list(review.summary(report, dict(base='a', tested='c')))
        report['review']['calls'].clear()
        with self.assertRaisesRegex(ValueError, 'coverage'):
            list(review.summary(report, refs))

    def test_package_rules_are_visible_from_both_starting_directories(self):
        tool = Path('tools/bin/ctx').resolve()
        expected = ['AGENTS.md', 'packages/publication/AGENTS.md']
        for cwd, path in [('.', 'packages/publication/src/Queries'), ('packages/publication', 'src/Queries')]:
            self.assertEqual(expected, subprocess.check_output(
                [tool, 'rules', path], cwd=cwd, text=True).splitlines())

    def test_gate_requires_every_job(self):
        # Exercise the actual final script without fetching or running PR code in the gate.
        source = Path('.github/workflows/ci.yml').read_text().split('\n  ci-gate:\n')[1]
        script = textwrap.dedent(source.split("python3 - <<'PY'\n")[1].split('\n          PY')[0])
        jobs = {line.strip()[2:]: {'result': 'success'} for line in
                source.split('    needs:\n')[1].split('    runs-on:')[0].splitlines()}
        for state in ('success', 'skipped', 'failure', 'cancelled', 'missing'):
            with self.subTest(state=state):
                results = {**jobs, 'tests-cms': {'result': state}}
                if state == 'missing':
                    del results['tests-cms']
                result = subprocess.run([sys.executable, '-c', script], capture_output=True,
                                        env={'RESULTS_JSON': json.dumps(results)}, text=True)
                self.assertEqual(result.returncode, int(state != 'success'), result.stderr)
                if state != 'success':
                    self.assertIn('tests-cms', result.stderr)

    def test_every_test_is_selected_by_regular_suites_or_isolated_release_tests(self):
        remaining = set(Path('tests').rglob('*Test.php'))
        for selection in (('unit', 'arch', 'templates', 'pg'), ('static', 'cms', 'store')):
            covered = set().union(*(review.suite_files(name) for name in selection))
            self.assertEqual(remaining - covered, {Path('tests/Acceptance/Bootstrap/BootstrapTrustTest.php'),
                                                   Path('tests/Issuer/IssuerBoundaryTest.php')})


if __name__ == '__main__':
    unittest.main()
