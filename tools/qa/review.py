"""Publish the architecture review and check the CMS suite's execution evidence."""
import argparse
from html import escape
import json
import os
from pathlib import Path
import subprocess
import tempfile
from xml.etree import ElementTree

REPORT = Path('build/benchmarks/architecture-pr.json')
REQUIRED = {
    'test_import_rechecks_write_permission_after_waiting_for_the_grant_lock',
    'test_legacy_graph_import_never_confirms_images_and_rechecks_the_actor_on_retry',
    'test_ai_developer_cli_commands_emit_valid_json_and_scaffold_compilable_code',
}


def check_tests(path):
    passed = {case.attrib['name'] for case in ElementTree.parse(path).iter('testcase')
              if not len(case) and int(case.attrib['assertions']) > 0}
    missing = REQUIRED - passed
    if missing:
        raise ValueError(f'Missing successful CMS tests: {sorted(missing)}')
    print('CMS contracts passed:', ', '.join(sorted(REQUIRED)))


def git(*args):
    return subprocess.check_output(['git', *args], text=True).rstrip('\n')


def revisions(base_ref):
    tested = git('rev-parse', 'HEAD')
    head = tested
    if base_ref:
        base = git('rev-parse', '--verify', '--end-of-options', base_ref + '^{commit}')
        if git('merge-base', base, tested) != base:
            raise ValueError('Base is not an ancestor. Review the current integration tree.')
    else:
        pr = json.loads(Path(os.environ['GITHUB_EVENT_PATH']).read_text())['pull_request']
        base, head = pr['base']['sha'], pr['head']['sha']
        if tested != os.environ['GITHUB_SHA'] or git('show', '-s', '--format=%P', tested).split() != [base, head]:
            raise ValueError('PR base/head do not match the tested merge parents')
    return {'base': base, 'head': head, 'tested': tested, 'tree': git('rev-parse', 'HEAD^{tree}')}


def compare(refs, local):
    # Both snapshots use the same analyzer and dependencies, including when those change in the PR.
    subprocess.run(['git', 'diff', '--check', refs['base'], refs['tested']], check=True)
    subprocess.run(['git', 'diff', '--exit-code', '--quiet', 'HEAD'], check=True)
    run = ['scripts/run-qa.sh', 'exec'] if local else []
    with tempfile.TemporaryDirectory(dir='build') as root:
        for side in ('base', 'tested'):
            dest = Path(root) / side
            dest.mkdir()
            git_paths = ['app', 'bootstrapper', 'core', 'packages', 'phpstan.neon']
            with (Path(root) / 'source.tar').open('wb') as stream:
                subprocess.run(['git', 'archive', refs[side], *git_paths], stdout=stream, check=True)
            subprocess.run(['tar', 'xf', root + '/source.tar', '-C', dest], check=True)
            command = [*run, 'sh', '-ec', 'cd "$1" && shift && php ../../../tools/qa/architecture.php --review "$@"',
                       '_', str(dest.resolve().relative_to(Path.cwd()))]
            if side == 'tested':
                command.append('--baseline=../base.json')
            with (Path(root) / (side + '.json')).open('wb') as output:
                subprocess.run(command, stdout=output, check=True)
        report = json.loads((Path(root) / 'tested.json').read_text())
    # No path filter. Moves keep both endpoints, even outside the PHP sample.
    files = git('diff', '--no-renames', '--name-status', refs['base'], refs['tested']).splitlines()
    return dict(report, revisions=refs, files=files)


def summary(report, refs):
    if report['revisions'] != refs:
        raise ValueError('Architecture evidence belongs to a different revision')
    if report['schema'] != 1 or not report['packages'] or not report['review']['methods']:
        raise ValueError('Incomplete architecture review')
    if len(report['review']['calls']) != report['summary']['files']:
        raise ValueError('Incomplete file coverage')
    changes = report['changes'] or {}
    methods = changes.get('methods', {})
    yield '### Архитектура · architecture-pr.json'
    yield f"База `{refs['base']}` · проверено `{refs['tested']}`"
    yield f"Файлов в diff {len(report['files'])}, PHP в анализе {report['summary']['files']}"
    yield ''
    for scope, metrics in (report['delta'] or {}).items():
        yield f"- `{escape(scope)}` " + ', '.join(f'{key} {n:+}' for key, n in metrics.items())
    yield ''
    wide = sum(row['after'] is not None and row['after']['params'] > 7
               and row['after']['params'] > (row['before'] or {}).get('params', 0) for row in methods.values())
    fields = sum((row['after'] or 0) > (row['before'] or 0) for row in changes.get('publicFields', {}).values())
    yield f'Новых или выросших сигнатур с более чем 7 параметрами {wide}. Рост числа публичных полей у {fields} типов.'
    yield ''
    yield 'Изменения по разделам · ' + ', '.join(f'{key} {len(changes.get(key, {}))}' for key in report['review'])
    yield ''
    yield '| Методы с изменившимися метриками | Число | public | Σ CC | Вызовы |'
    yield '|---|---:|---:|---:|---:|'
    for side, label in (('before', 'До'), ('after', 'После')):
        rows = [pair[side] for pair in methods.values() if pair[side] is not None]
        yield f'| {label} | {len(rows)} | ' + ' | '.join(str(sum(row[k] for row in rows))
                                                         for k in ('public', 'cc', 'calls')) + ' |'
    if methods:
        yield ''
        yield 'Путь и метод · CC / глубина / параметры / вызовы / строки / public'
        yield '<pre>'
        for key, pair in list(methods.items())[:60]:
            def values(row):
                return ' / '.join(str(row[k]) for k in ('cc', 'depth', 'params', 'calls', 'loc', 'public')) if row else '∅'
            yield f"{escape(key)}  {values(pair['before'])} → {values(pair['after'])}"
        yield '</pre>'
        if len(methods) > 60:
            yield 'Показаны первые 60 методов. Все пары есть в JSON.'
    yield 'Проверьте границы, условия отказа и стоимость всей цепочки вручную.'


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument('--base')
    mode.add_argument('--pr', action='store_true')
    mode.add_argument('--junit', type=Path)
    args = parser.parse_args()
    if args.junit:
        check_tests(args.junit)
        return
    REPORT.parent.mkdir(parents=True, exist_ok=True)
    REPORT.unlink(missing_ok=True)
    if args.base == '':
        parser.error('Base required')
    refs = revisions(args.base)
    report = compare(refs, not args.pr)
    with REPORT.with_suffix('.tmp').open('w') as stream:
        json.dump(report, stream, ensure_ascii=False)
    data = json.loads(REPORT.with_suffix('.tmp').read_text())
    if data != report:
        raise ValueError('Incomplete architecture artifact')
    print('\n'.join(summary(data, refs)))
    REPORT.with_suffix('.tmp').replace(REPORT)
    if not args.pr:
        print(f'{REPORT} · Тесты и сборки этим запуском не выполнялись.')


if __name__ == '__main__':
    main()
