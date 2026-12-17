"""Диспетчер читает этот журнал. Никаких запусков продукта, моделей, очистки или слияний."""
import argparse
import fcntl
import json
import os
from pathlib import Path
import shutil
import sys
import tempfile
import time

import packets
from packets import PLAN, KEYS, require, sha
from flow import Queue, stamp


def pressure(gib, inodes, paused=False):
    if gib<18 or (inodes is not None and inodes<50000):
        return 'STOP'
    if paused and (gib<22 or (inodes is not None and inodes<100000)):
        return 'STOP'
    if gib<20 or (inodes is not None and inodes<100000):
        return 'HOLD'
    return 'SERIAL' if gib<30 else 'OK'


def disks(volumes, hold=()):
    mounts={}
    for v in volumes:
        path=Path(v['path']).expanduser().resolve(strict=True)
        require(path.is_dir(), 'ожидается каталог '+str(path))
        device=str(path.stat().st_dev)
        fs=os.statvfs(path)
        row=mounts.setdefault(device,dict(paths=[],reserve=0,files=0,free=fs.f_bavail*fs.f_frsize/2**30,
                                         inodes=fs.f_favail if fs.f_files else None))
        for a in ('reserve','files'):
            require(type(v.get(a,0)) is int and v.get(a,0)>=0, 'резерв должен быть целым неотрицательным')
            row[a]+=v.get(a,0)
        if str(path) not in row['paths']:
            row['paths'].append(str(path))
    for dev,m in mounts.items():
        space=m['free']-m['reserve']
        left=None if m['inodes'] is None else m['inodes']-m['files']
        m['mode']=pressure(space,left,dev in hold)
        m['remainingGiB']=round(space,2)
        del m['free']
    return mounts


def sample(state):
    volumes=[{'path':Path.cwd()}, {'path':tempfile.gettempdir()}]
    hold=[]
    if state:
        volumes.append({'path':state})
        settings=json.loads((state/'volumes.json').read_text())
        require(isinstance(settings,list) and settings,'нужна карта томов')
        volumes+=settings
        lock=state/'disk-hold.json'
        if lock.exists():
            hold=json.loads(lock.read_text())
    rows=disks(volumes,hold)
    stops=sorted(k for k,m in rows.items() if m['mode']=='STOP')
    if state and stops!=hold:
        tmp=state/'disk-hold.tmp'
        tmp.write_text(json.dumps(stops))
        os.replace(tmp,lock)
    modes={d['mode'] for d in rows.values()}
    return next(m for m in ['STOP','HOLD','SERIAL','OK'] if m in modes),rows


def replay(state, plan=None):
    q=Queue(state, plan)
    path=state/'events.jsonl'
    if path.exists():
        for num,line in enumerate(path.read_text().splitlines(),1):
            try:
                q.apply(json.loads(line))
            except (KeyError,ValueError,TypeError,OSError) as exc:
                raise ValueError(f'строка журнала {num} · {exc}') from exc
    return q


def skeleton(q,k,kind):
    o=q.ops[k]
    if kind=='start':
        e=dict(task=k,kind=kind,actor=o['executor'],base='',brief=q.digest(k),repo='flexcms',
               inputs=q.inputs(k),criteria=q.criteria(k),executor=o['executor'],reviewer=o['reviewer'],slot=o['slot'])
        if q.plan and not q.approved_base:
            e['ownerApproval']=''
        return e
    r=q.rows[k]
    e={x:r[x] for x in ('task','repo','base','brief','round')}
    e.update(kind=kind,stamp=stamp(r),actor=r['reviewer'] if r['stage']=='review' else r['executor'])
    if q.plan and kind=='withdraw':
        e.update(actor='dispatcher',cause='',ownerDecision='',affected=q.plan.affected(q.rows,k))
    elif q.plan and kind=='repair':
        e.update(actor='dispatcher')
    elif q.plan and kind=='conflict':
        e.update(actor='dispatcher',analyst='Astra Medium',cause='',change='',exitCheck='',newBase='')
    elif q.plan and kind=='accept':
        e.update(actor='dispatcher',candidate=r['candidate'],ownerAcceptance='')
    elif kind in ('rebaseline','reopen'):
        e.update(actor='dispatcher',cause='',newBrief=q.digest(k),newCriteria=q.criteria(k))
        if kind=='reopen':
            e.update(ownerDecision='',scopeChange='',newBase='',analyst='Astra Medium' if q.plan else 'Neon')
        else:
            e.update(checkReceipt='',reviewer=r['reviewer'])
    elif kind=='progress':
        e.update(artifact='', result='', failedCheck='')
    elif kind=='pause':
        e.update(actor='dispatcher',reason='')
    elif kind=='resume':
        e.update(actor='dispatcher',analyst='Astra Medium' if q.plan else 'Neon',cause='',change='',exitCheck='')
    elif kind in ('candidate','review'):
        review=kind=='review'
        e['candidate']=r['candidate'] if review else ''
        ids=r['focus'] if review else KEYS
        checks = dict.fromkeys(ids,'') if q.plan else {
            key:dict.fromkeys(('step','expected','observed','artifact'),'') for key in ids}
        proof=dict(checks=checks)
        if review:
            if q.plan:
                e.update(batch=q.plan.review_batch(q,k)['batch'],splitReason='')
            proof.update(report=r['report'],findings=[],verdict='')
            if r['round']==2:
                proof['rechecked']=list(r['issues'])
        else:
            if q.plan:
                e['handoff']=''
            if k=='T14':
                proof.update(p6='',composition='',ownerReceipt='',upstreamChanged=None,recheckReceipt={})
            if r['round']==2:
                proof.update(addressed=list(r['issues']),delta=[])
        e['evidence']=proof
    elif kind=='finish':
        e.update(actor='dispatcher',candidate=r['candidate'],receipt=r['receipt'],integration='')
        if not q.plan:
            e['lesson']=''
        if not q.plan and k=='T19':
            e['ownerAcceptance']=''
    elif q.plan and kind=='optimize':
        require(q.pending and (k,kind)==(q.pending['task'],q.pending['kind']), 'нет такого шага после finish')
        e.update(q.pending)
        e.update(result='',action='',measure='')
    return e


def record(state,q,e,now,mode):
    if e['kind'] in ('start','resume','reopen','repair'):
        require(mode in ('OK','SERIAL'), 'нет места под новую выдачу')
        if mode=='SERIAL':
            stages=('active','fix') if q.plan else ('active','review','fix')
            require(not any(r['stage'] in stages for r in q.rows.values()),'один слот')
    e['at']=now
    if e['kind'] in ('review','candidate'):
        bundle=e.pop('evidence')
        for k in ('task','repo','base','brief','round','actor','stamp','candidate'):
            bundle[k]=e[k]
        blob=(json.dumps(bundle,ensure_ascii=False,sort_keys=True,indent=2)+'\n').encode()
        e['proof']=sha(blob)
        path=state/(e['proof']+'.json')
        if not path.exists():
            with path.open('xb') as f:
                f.write(blob)
                f.flush()
                os.fsync(f.fileno())
    q.apply(e,True)
    with (state/'events.jsonl').open('a') as f:
        f.write(json.dumps(e,ensure_ascii=False)+'\n')
        f.flush()
        os.fsync(f.fileno())


def output(obj):
    print(json.dumps(obj,ensure_ascii=False),flush=True)


def inspect_run(state,args,plan=None):
    with (state/'queue.lock').open('a') as lock:
        fcntl.flock(lock,fcntl.LOCK_EX)
        now=int(time.time())
        q=replay(state,plan)
        if args.action=='template':
            output(skeleton(q,args.task,args.kind))
            return
        mode,volumes=sample(state)
        if args.action=='record':
            record(state,q,json.loads(args.event.read_text()),now,mode)
        report=q.report(now)
        report.update(at=now,mode=mode,volumes=volumes)
        stages=('active','fix') if plan else ('active','fix','review')
        if mode in ('HOLD','STOP') or (mode=='SERIAL' and any(r['stage'] in stages for r in q.rows.values())):
            report['eligible']=[]
            if plan:
                report['repairs']=[]
        if plan and args.compact:
            report=plan.compact(report)
        output(report)


def main(plan=None):
    documents = plan or packets
    roles = ['executor','review','scout','diagnose','optimize' if plan else 'retro']
    kinds = ['start','candidate','review','progress','pause','resume','finish','rebaseline','reopen']
    if plan:
        kinds.extend(['repair','conflict','optimize','withdraw','accept'])
    parser=argparse.ArgumentParser(description=__doc__)
    subs=parser.add_subparsers(dest='action',required=True)
    for name in ('check','render','preflight'):
        subs.add_parser(name)
    subs.add_parser('brief').add_argument('task',choices=documents.TASKS)
    prompts=subs.add_parser('prompt')
    prompts.add_argument('task',choices=documents.TASKS)
    prompts.add_argument('role',choices=roles)
    for cmd in ('status','watch','template','record'):
        sub=subs.add_parser(cmd)
        sub.add_argument('state',type=Path)
        if plan and cmd!='template':
            sub.add_argument('--compact',action='store_true',help='только сводка очереди W2')
        if cmd=='template':
            sub.add_argument('task',choices=documents.TASKS)
            sub.add_argument('kind',choices=kinds)
        if cmd=='record':
            sub.add_argument('event',type=Path)
        if cmd=='watch':
            sub.add_argument('--seconds',type=int,default=60)
    args=parser.parse_args()
    if args.action in ('check','render'):
        documents.verify(args.action=='render')
    elif args.action=='brief':
        documents.digest(args.task)
        print(documents.make(args.task),end='')
    elif args.action=='prompt':
        print(documents.prompt(args.task,args.role))
    elif args.action=='preflight':
        documents.verify()
        mode,volumes=sample(None)
        output(dict(mode=mode,volumes=volumes,tools={x:shutil.which(x) for x in
          ('php','composer','node','pnpm','psql','pg_basebackup','docker','agy','codex')}))
    else:
        state=args.state.resolve(strict=True)
        require(state.is_dir() and PLAN.parent not in (state,*state.parents),'журнал хранить вне проекта')
        require(state.stat().st_mode & 0o077==0,'нужен закрытый каталог состояния (0700)')
        if plan:
            plan.validate_state(state)
        else:
            require(state.name!='w2', 'для W2 использовать w2.py')
        while True:
            inspect_run(state,args,plan)
            if args.action!='watch':
                break
            time.sleep(max(args.seconds,5))


if __name__=='__main__':
    try:
        main()
    except (ValueError,KeyError,TypeError,OSError) as exc:
        print('STOP · '+str(exc),file=sys.stderr)
        sys.exit(2)

