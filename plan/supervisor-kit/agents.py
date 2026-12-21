"""Запуск одной роли W2 и наблюдение за процессами. Журнал меняет только Neon через w2.py."""
import argparse
import fcntl
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import time

import w1
import w2
from flow import read_proof
from packets import PLAN, require

ROOT = PLAN.parent


def compact(obj):
    return json.dumps(obj,ensure_ascii=False,separators=(',',':'))


def request(q, role, task, note='', split=''):
    """Сформировать ровно один пакет, включая независимые результаты всех T группы."""
    require(task in w2.TASKS,'нужна T20–T46')
    row=q.rows.get(task,{})
    tasks=[task]
    if role=='executor':
        require(row.get('stage') in ('active','fix'), 'сначала start, repair или resume')
    elif role=='review':
        require(row.get('stage')=='review', 'сначала candidate')
        group=w2.review_batch(q,task)
        require(not group['waiting'] or split.strip(), 'ждём '+','.join(group['waiting'])+' или нужна причина --split')
        tasks=list(group['batch'])
    elif role=='optimize':
        require(q.pending and q.pending['task']==task, 'нет такого окна optimize')
    if role in ('executor','review'):
        require(not set(tasks)&q.stale(),'устарел brief или вход')
    sections=['FlexCMS W2. Не делегируй, не пиши в журнал, не трогай соседние репозитории.']
    if role in ('executor','review'):
        sections.append('Пути от корня: plan/product-launch/wave2/briefs/Txx.md, '
                        'plan/product-launch/WAVE2-EXECUTION-PROMPT.md (раздел «Один handoff»).')
    if role=='executor':
        sections.append('Каждую тяжёлую команду стенда (PG, build, recovery, Docker) выполняй '
                        f'под общей блокировкой flock -x "{q.directory}/stand.lock" команда аргументы. '
                        'Освободи её после прогона и teardown. Если нет доступа, верни команду Neon.')
    if role=='review':
        sections.append('Одна проверка группы. По каждой T читай git diff BASE_SHA..CANDIDATE_SHA и '
                        'git show CANDIDATE_SHA:путь. Выдай JSON-массив заполненных форм. '
                        'Сохрани batch, stamp и report. Не изменяй файлы.')
    if role=='optimize':
        sections.append(compact(dict(window=q.pending,metrics=q.metrics[-w2.WINDOW:],
                                     previous=q.tuning,eligible=q.report(q.now)['eligible'])))
    if role=='executor' and q.tuning:
        sections.append('Применимая рекомендация по процессу: '+q.tuning['action'])
    for k in tasks:
        r=q.rows.get(k,{})
        if role=='review' and k!=tasks[0]:
            sections.append(f"{k} · SHA-256 {r['brief']}\n"+w2.make(k))
        else:
            sections.append(w2.prompt(k,role))
        if r:
            sections.append(compact(dict(BASE_SHA=r['base'],inputs=r['inputs'],stage=r['stage'],
                                         round=r['round'],revision=r['revision'],reason=r.get('reason'))))
        if role=='review':
            form=w1.skeleton(q,k,'review')
            form['splitReason']=split
            sections.extend(['CANDIDATE_SHA='+r['candidate'],compact(read_proof(q.directory,r['report'])),
                             (q.directory/r['handoff']).read_text(),compact(form)])
        if role in ('executor','review','diagnose') and r.get('receipt'):
            sections.append('Предыдущее заключение: '+compact(read_proof(q.directory,r['receipt'])))
        if role in ('executor','review') and r.get('lastChange'):
            sections.append('Решение архитектора и проверка выхода: '+r['lastChange']+' / '+r['exitCheck'])
        if 'integration' in r.get('issues',{}):
            sections.append('Конфликт интеграции. Открыт ID integration, сверить S и I от новой базы.')
    if note:
        sections.append('Контекст диспетчера: '+note)
    return tasks,'\n\n'.join(sections)


def command(role, task, message, output):
    family,effort=w2.actor(task,role).split()
    model=w2.MODELS[family]
    if family=='Hydrogen':
        return ['agy','--model',model,'--mode','plan','--sandbox','--disable-slash-commands','-p',message]
    sandbox='workspace-write' if role=='executor' else 'read-only'
    return ['codex','exec','--ephemeral','--sandbox',sandbox,'--model',model,
            '-c',f'model_reasoning_effort="{effort.lower()}"','-o',str(output),'-']


def git(tree,*args):
    return subprocess.check_output(['git','-C',str(tree),*args],text=True).strip()


def check_tree(q, role, task, tree):
    require(Path(git(tree,'rev-parse','--show-toplevel')).resolve()==tree,'укажи корень worktree')
    common=git(tree,'rev-parse','--path-format=absolute','--git-common-dir')
    require(common==git(ROOT,'rev-parse','--path-format=absolute','--git-common-dir'),'чужой репозиторий')
    if role=='executor':
        require(tree!=ROOT and (tree/'.git').is_file() and ROOT not in tree.parents,
                'нужен отдельный linked worktree исполнителя')
        require(git(tree,'branch','--show-current')=='w2/'+task,'ожидается ветка w2/'+task)
        r=q.rows[task]
        if 'integration' in r.get('issues',{}) and Path(git(tree,'rev-parse','--absolute-git-dir'),'MERGE_HEAD').exists():
            require(git(tree,'rev-parse','MERGE_HEAD')==r['base'],'сливается другая база')
        else:
            git(tree,'merge-base','--is-ancestor',r['base'],'HEAD')
        for parent in r['inputs'].values():
            git(tree,'merge-base','--is-ancestor',parent,r['base'])
        if r['stage']=='fix':
            git(tree,'merge-base','--is-ancestor',r['candidate'],'HEAD')


def jobs(runs):
    result=[]
    for path in sorted(runs.glob('*/job.json'),key=lambda p:p.stat().st_mtime,reverse=True):
        job=json.loads(path.read_text())
        here=path.parent
        with (here/'running').open() as lock:
            try:
                fcntl.flock(lock,fcntl.LOCK_SH|fcntl.LOCK_NB)
                end=here/'exit.json'
                status=json.loads(end.read_text())['code'] if end.exists() else 'interrupted'
            except BlockingIOError:
                status='running'
        if status!='running' and len(result)>=6:
            continue
        age=int(time.time()-(here/'log').stat().st_mtime)
        result.append(dict(run=here.name,status=status,logAgeSeconds=age,**job))
    return result


def launch(runs, tree, role, task, tasks, message):
    runs.mkdir(mode=0o700,exist_ok=True)
    # Блокировки наследует и CLI. Потеря родительского процесса не разрешает второго писателя.
    key=role+'-'+(w2.TASKS[task]['group'] if role=='review' else task)
    with (runs/(key+'.lock')).open('a') as lock:
        fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
        here=Path(tempfile.mkdtemp(prefix=key+'-',dir=runs))
        (here/'prompt').write_text(message)
        output=here/'result'
        cmd=command(role,task,message,output)
        with (here/'running').open('w') as active, (here/'log').open('w') as log:
            fcntl.flock(active,fcntl.LOCK_EX)
            with (here/'prompt').open() as source:
                scout=role=='scout'
                with output.open('w') as result:
                    proc=subprocess.Popen(cmd,cwd=tree,stdin=subprocess.DEVNULL if scout else source,
                                          stdout=result if scout else log,stderr=log,
                                          pass_fds=(lock.fileno(),active.fileno()))
                    meta=dict(pid=proc.pid,role=role,actor=w2.actor(task,role),tasks=tasks,tree=str(tree))
                    (here/'job.tmp').write_text(compact(meta))
                    (here/'job.tmp').replace(here/'job.json')
                    print(compact(dict(run=str(here),**meta)),flush=True)
                    code=proc.wait()
            if code==0 and not output.read_text().strip():
                code=1
            (here/'exit.json').write_text(compact(dict(code=code,at=int(time.time()))))
            return code


def main():
    os.umask(0o077)
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('state',type=Path)
    parser.add_argument('role',choices=['status','executor','review',*w2.POST])
    parser.add_argument('task',nargs='?',choices=w2.TASKS)
    parser.add_argument('--tree',type=Path,default=ROOT)
    parser.add_argument('--note',type=Path,help='короткий файл с фактами, путями и следующим действием')
    parser.add_argument('--split',default='',help='почему нельзя дождаться полной группы')
    parser.add_argument('--dry-run',action='store_true')
    args=parser.parse_args()
    state=args.state.resolve(strict=True)
    require(state.is_dir() and state.stat().st_mode & 0o077==0 and ROOT not in state.parents,
            'нужен закрытый W2_STATE вне Git')
    w2.validate_state(state)
    runs=state/'runs'
    if args.role=='status':
        print(compact(jobs(runs)))
        return 0
    note=args.note.read_text() if args.note else ''
    tree=args.tree.resolve(strict=True)
    with (state/'queue.lock').open('a') as lock:
        fcntl.flock(lock,fcntl.LOCK_EX)
        q=w1.replay(state,w2)
        tasks,message=request(q,args.role,args.task,note,args.split)
        check_tree(q,args.role,args.task,tree)
        if args.role=='executor':
            require(w1.sample(state)[0] in ('OK','SERIAL'),'недостаточно места')
            if not args.dry_run:
                (state/'stand.lock').touch(exist_ok=True)
    if args.dry_run:
        print(message)
        return 0
    return launch(runs,tree,args.role,args.task,tasks,message)


if __name__=='__main__':
    try:
        sys.exit(main())
    except BlockingIOError:
        sys.exit('Уже запущено. Сверь agents.py STATE status и результат.')
    except (KeyError,ValueError,TypeError,OSError,subprocess.CalledProcessError) as exc:
        sys.exit('W2 · '+str(exc))
