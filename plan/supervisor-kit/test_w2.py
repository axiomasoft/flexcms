"""Проверки плана W2. Все события синтетические, журнал только в TemporaryDirectory."""
from copy import deepcopy
from graphlib import CycleError
import json
from pathlib import Path
import re
import subprocess
import sys
import tempfile
import threading
import time
import unittest
from unittest.mock import patch

import agents
import packets
import w1
import w2


class Documents(unittest.TestCase):
    def test_complete_graph(self):
        roots = {k for k,t in w2.TASKS.items() if not t['startAfter']}
        self.assertEqual(roots, {'T20','T21','T25','T29'})
        self.assertEqual([k for k,t in w2.TASKS.items() if not t['feeds']],['T46'])
        self.assertEqual(len(w2.TASKS),27)
        self.assertEqual({t['executor'] for t in w2.OPS.values()},{'Sol','Astra'})
        self.assertEqual({t['reviewer'] for t in w2.OPS.values()},{'Astra'})
        self.assertEqual(len(w2.GROUPS),13)
        self.assertEqual(w2.POST,dict(optimize='Astra Medium',diagnose='Astra Medium',scout='Hydrogen Low'))
        self.assertEqual(w2.OUTSIDE,{f'W2-{i:02}' for i in (1,2,13,14,15,17,19)})
        self.assertTrue(w2.TASKS['T46']['contracts']==[f'C{i}' for i in range(1,11)])
        self.assertEqual(w2.TASKS['T46']['journeys'], [f'J{i}' for i in range(1,9)])
        with self.assertRaises(ValueError):
            json.loads('{"T20":1,"T20":2}', object_pairs_hook=w2.unique)

    def test_baseline_and_test_dependencies(self):
        files = set(subprocess.check_output(
            ['git','ls-tree','-r','--name-only',w2.BASE],cwd=packets.PLAN.parent,text=True
        ).splitlines())
        existing = {Path(p).stem for p in files if p.endswith('Test.php')}
        planned = {t['plannedTest']:k for k,t in w2.TASKS.items()}
        self.assertFalse(existing & planned.keys())
        for k,t in w2.TASKS.items():
            available = {k}
            pending = list(t['startAfter'])
            while pending:
                parent = pending.pop()
                if parent not in available:
                    available.add(parent)
                    pending.extend(w2.TASKS[parent]['startAfter'])
            body = w2.source(k).read_text()
            for path in re.findall(r'\]\(\.\./\.\./\.\./\.\./([^#)]+)',body):
                self.assertIn(path,files,k)
            for test in re.findall(r'\b[A-Z][A-Za-z0-9]+Test\b',body):
                self.assertTrue(test in existing or planned.get(test) in available,(k,test))

    def test_bad_edges(self):
        for bad in (['T19'], ['T20','T20'], []):
            ops=deepcopy(w2.OPS)
            ops['T46']['startAfter']=bad
            with self.assertRaises(ValueError):
                w2.graph(ops)
        ops=deepcopy(w2.OPS)
        ops['T20']['startAfter']=['T23']
        with self.assertRaises(CycleError):
            w2.graph(ops)
        ops=deepcopy(w2.OPS)
        ops['T39']['backlog']=[]
        with self.assertRaises(ValueError):
            w2.graph(ops)

    def test_groups_must_be_independent_and_complete(self):
        for change in (['T21','T21'],['T21','T31'],['T21','T25']):
            with self.assertRaises(ValueError):
                w2.graph(w2.OPS,groups=dict(w2.GROUPS,G01=change))

    def test_forbidden_assignments(self):
        for bad in [dict(reviewer='Hydrogen'),dict(reviewer='Neon'),dict(executor='Hydrogen'),
                    dict(executor='Neon'),dict(slot='pool'),dict(effort='low')]:
            ops=deepcopy(w2.OPS)
            ops['T20'].update(bad)
            with self.assertRaises(ValueError):
                w2.graph(ops)

    def test_prompts(self):
        for k,op in w2.OPS.items():
            brief=w2.make(k)
            self.assertIn(op['plannedTest']+'.php',brief)
            self.assertEqual(w2.digest(k),w2.sha(brief.encode()))
            self.assertEqual(brief.count('## Общая приёмка'),1)
            for role in ('executor','review'):
                prompt=w2.prompt(k,role)
                self.assertTrue(prompt.endswith(brief))
                self.assertIn(w2.digest(k),prompt)
                self.assertIn('corex_scope_tickets',prompt)
                self.assertTrue(prompt.startswith(w2.actor(k,role)))
            for role,model in w2.POST.items():
                self.assertTrue(w2.prompt(k,role).startswith(model))
                if role!='scout':
                    self.assertNotIn('Hydrogen',model)

    def test_agent_commands(self):
        for role,task,model,effort in [('executor','T20','gpt-6.1-sol','medium'),
                                       ('executor','T21','gpt-6.3-astra','high'),
                                       ('review','T21','gpt-6.3-astra','high'),
                                       ('diagnose','T21','gpt-6.3-astra','medium'),
                                       ('optimize','T29','gpt-6.3-astra','medium')]:
            args=agents.command(role,task,'body','out')
            self.assertIn(model,args)
            self.assertIn(f'model_reasoning_effort="{effort}"',args)
            self.assertIn('--ephemeral',args)
            self.assertIn('workspace-write' if role=='executor' else 'read-only',args)
        self.assertIn('gemini-4-hydrogen-low',agents.command('scout','T29','body','out'))

    def test_criteria(self):
        body=w2.source('T20').read_text()
        for letter in w2.KEYS:
            prefix='- **'+letter+'** '
            for broken in (body.replace(prefix,'',1),body+prefix+'повтор\n'):
                with self.assertRaises(ValueError):
                    w2.validate_task('T20',broken)

    def test_links_and_stale_brief(self):
        for path in [*packets.W.glob('tasks/*.md'),*packets.W.glob('briefs/*.md'),packets.ROSTER]:
            w2.check_links(path)
        with tempfile.TemporaryDirectory() as tmp:
            task=Path(tmp)/'test.md'
            task.write_text('[ссылка](broken.md)')
            with self.assertRaises(ValueError):
                w2.check_links(task)
            task.write_text(w2.source('T20').read_text().replace('Показать','Измерить'))
            with patch('w2.source',return_value=task):
                with self.assertRaises(ValueError):
                    w2.digest('T20')
        w2.verify()


class Journal(unittest.TestCase):
    def setUp(self):
        d=tempfile.TemporaryDirectory()
        self.addCleanup(d.cleanup)
        self.root=Path(d.name)/'w2'
        self.root.mkdir(mode=0o700)
        (self.root/'volumes.json').write_text(json.dumps([dict(path=d.name)]))
        self.tick=1

    def replay(self):
        return w1.replay(self.root,w2)

    def handoff(self,e):
        k=e['task']
        profiles=w2.OPS[k]['profiles']
        test=dict(command='fixture',count=1,result='pass',log='fixture.log')
        h=dict(BASE_SHA=e['base'], CANDIDATE_SHA=e['candidate'],profiles=profiles,
               tests=dict.fromkeys(profiles,test),deferred=[])
        if k=='T25':
            h.update(upstreamMain='b67a0dd1953074ee1dee4f1754199313ef2b7b18',inclusion='diverged')
        if k in ('T43','T44','T45','T46'):
            h['release']=dict(product='a'*40,cms='b'*64,store='c'*64)
        if k=='T44':
            h.update(browserSites=2,wrongTargets=0)
        if k=='T45':
            h.update(rtoSeconds=1800,writePauseSeconds=120,
                     physicalPitr=True,lostOrders=0,newPosts=0,openTickets=0)
        if k=='T46':
            h['openTickets']=0
        path=self.root/k/e['base']/str(e['round'])/e['candidate']/'handoff.json'
        path.parent.mkdir(parents=True,exist_ok=True)
        path.write_text(json.dumps(h))
        e['handoff']=str(path.relative_to(self.root))
        return h

    def form(self,k,kind):
        e=w1.skeleton(self.replay(),k,kind)
        if kind=='start':
            e['base']='a'*40
            if 'ownerApproval' in e:
                e['ownerApproval']='approval.txt'
                (self.root/e['ownerApproval']).write_text('approved W2 '+e['base'])
        elif kind in ('candidate','review'):
            p=e['evidence']
            p['checks']=dict.fromkeys(p['checks'],'synthetic')
            if kind=='candidate':
                e['candidate']=('b' if e['round']==1 else 'c')*40
                self.handoff(e)
            else:
                p['verdict']='pass'
                if w2.review_batch(self.replay(),k)['waiting']:
                    e['splitReason']='synthetic partial group'
        elif kind=='finish':
            e['integration']='e'*40
        elif kind=='optimize':
            e.update(result='fixture',action='reuse image',measure='wait seconds')
        return e

    def log(self,e,mode='OK'):
        self.tick+=1
        w1.record(self.root,self.replay(),e,self.tick,mode)

    def send(self,k,*kinds):
        for kind in kinds:
            self.log(self.form(k,kind))

    def reject(self,k,blocking='security'):
        e=self.form(k,'review')
        e['evidence'].update(verdict='changes',findings=[
            dict(id='R1-1',criterion='N',blocking=blocking,where='fixture',repro='case',
                 expected='A',observed='B',fix='restore A')])
        self.log(e)

    def test_isolation(self):
        w2.validate_state(self.root.resolve())
        for path in (self.root.parent/'w1',Path.home()/'.local/state/flexcms/w1/w2'):
            with self.assertRaises(ValueError):
                w2.validate_state(path)
        (self.root/'events.jsonl').symlink_to(self.root/'volumes.json')
        with self.assertRaises(ValueError):
            w2.validate_state(self.root)
        self.assertFalse(set(packets.TASKS)&set(w2.TASKS))

    def test_resources_and_inputs(self):
        for k,mode in (('T23','OK'),('T20','HOLD'),('T20','STOP')):
            with self.assertRaises(ValueError):
                self.log(self.form(k,'start'),mode)
        self.send('T20','start')
        self.assertEqual(set(self.replay().report(2)['eligible']),{'T21','T25','T29'})
        with self.assertRaises(ValueError):
            self.log(self.form('T29','start'),'SERIAL')
        self.send('T29','start')
        self.assertFalse(self.replay().report(3)['eligible'])
        self.send('T20','candidate','review','finish')
        with self.assertRaises(ValueError):
            self.log(dict(self.form('T23','start'),inputs={}))

    def test_r2_and_blocking(self):
        self.send('T20','start')
        e=self.form('T20','candidate')
        e['evidence']['checks'].pop('X')
        with self.assertRaises(ValueError):
            self.log(e)
        self.send('T20','candidate')
        for actor in ('Neon','Hydrogen'):
            with self.assertRaises(ValueError):
                self.log(dict(self.form('T20','review'),actor=actor))
        with self.assertRaises(ValueError):
            self.reject('T20','style')
        self.reject('T20')
        self.assertIn('T20',self.replay().report(self.tick)['repairs'])
        self.send('T20','repair')
        with self.assertRaises(ValueError):
            self.log(dict(self.form('T20','candidate'),candidate='b'*40))
        self.send('T20','candidate')
        self.assertEqual(list(self.form('T20','review')['evidence']['checks']),['N'])
        self.reject('T20')
        self.assertEqual(self.replay().rows['T20']['stage'],'frozen')
        for kind in ('start','candidate','resume','finish','review'):
            with self.assertRaises(ValueError):
                self.send('T20',kind)

        self.log(dict(self.form('T20','resume'),cause='root',change='narrow delta',exitCheck='probe'))
        e=self.form('T20','candidate')
        e['candidate']='f'*40
        self.handoff(e)
        self.log(e)
        self.assertEqual(self.form('T20','review')['evidence']['rechecked'],['R1-1'])
        self.send('T20','review','finish')

    def test_pause_diagnosis_and_recovery(self):
        self.send('T21','start')
        for i in range(2):
            for n in range(2):
                self.log(dict(self.form('T21','progress'),artifact=str(2*i+n)*64,
                              failedCheck='boot',result='broken'))
            self.assertEqual(self.replay().rows['T21']['stage'],'paused')
            e=dict(self.form('T21','resume'),cause='fixture',exitCheck='boot',change=f'change {i}')
            with self.assertRaises(ValueError):
                self.log(dict(e,analyst='Neon'))
            if i:
                with self.assertRaises(ValueError):
                    self.log(dict(e,change='change 0'))
            self.log(e)
        self.assertEqual(self.replay().rows['T21']['round'],1)
        self.assertEqual(self.replay().rows['T21']['corrections'],2)

    def test_group_review_and_scheduling(self):
        self.send('T21','start','candidate')
        q=self.replay()
        self.assertIn('T25',q.report(20)['eligible'])
        self.assertEqual(q.report(20)['reviews'][0]['waiting'],['T25','T29'])
        with self.assertRaises(ValueError):
            agents.request(q,'review','T21')
        with self.assertRaises(ValueError):
            self.log(dict(self.form('T21','review'),splitReason=''))
        self.send('T25','start','candidate')
        self.send('T29','start','candidate')
        keys,message=agents.request(self.replay(),'review','T25')
        self.assertEqual(keys,w2.GROUPS['G01'])
        forms=[self.form(k,'review') for k in keys]
        for k in keys:
            self.assertIn(w2.digest(k),message)
        with self.assertRaises(ValueError):
            self.log(dict(forms[0],batch={'T21':'a'*64}))
        with self.assertRaises(ValueError):
            self.log(dict(forms[0],batch={}))
        self.send('T20','start')
        self.reject('T21')
        with self.assertRaises(ValueError):
            self.log(self.form('T21','repair'),'SERIAL')
        for form in forms[1:]:
            self.log(form)
        self.send('T20','candidate')
        self.send('T21','repair')
        self.assertEqual(self.replay().rows['T21']['stage'],'fix')

    def test_runner_lock_and_monitor(self):
        runs=self.root/'runs'
        signal=self.root/'release'
        def fake(role,task,message,output):
            return [sys.executable,'-c',
                    'import pathlib,sys,time\n'
                    'for _ in range(100):\n'
                    ' if pathlib.Path(sys.argv[1]).exists(): break\n'
                    ' time.sleep(.02)\n'
                    'pathlib.Path(sys.argv[2]).write_text(sys.stdin.read())',str(signal),str(output)]
        args=(runs,self.root,'diagnose','T20',['T20'],'fixture')
        with patch('agents.command',fake):
            worker=threading.Thread(target=agents.launch,args=args)
            worker.start()
            try:
                for _ in range(100):
                    if agents.jobs(runs):
                        break
                    time.sleep(.01)
                self.assertEqual(agents.jobs(runs)[0]['status'],'running')
                with self.assertRaises(BlockingIOError):
                    agents.launch(*args)
            finally:
                signal.touch()
                worker.join()
        job,=agents.jobs(runs)
        self.assertEqual(job['status'],0)
        self.assertEqual((runs/job['run']/'result').read_text(),'fixture')

    def test_two_writers_in_distinct_trees(self):
        self.send('T21','start')
        self.send('T25','start')
        with self.assertRaises(ValueError):
            self.send('T20','start')
        with self.assertRaises(ValueError):
            agents.check_tree(self.replay(),'executor','T21',agents.ROOT)

    def test_integration_conflict_invalidates_pass(self):
        self.send('T21','start','candidate','review')
        old=self.form('T21','finish')
        conflict=dict(self.form('T21','conflict'),cause='overlap',change='merge shared role list',
                      exitCheck='test profile',newBase='d'*40)
        with self.assertRaises(ValueError):
            self.log(dict(conflict,newBase='a'*40))
        self.log(conflict)
        with self.assertRaises(ValueError):
            self.log(old)
        self.send('T21','repair')
        self.assertIn('test profile',agents.request(self.replay(),'executor','T21')[1])
        event=self.form('T21','candidate')
        self.assertEqual(event['base'],'d'*40)
        self.assertEqual(event['evidence']['addressed'],['integration'])
        with self.assertRaises(ValueError):
            self.log(deepcopy(event))
        event['evidence']['delta']=['S']
        self.log(event)
        self.assertEqual(set(self.form('T21','review')['evidence']['checks']),{'S','I'})
        self.send('T21','review','finish')
        summary=w2.compact(dict(self.replay().report(self.tick),mode='OK'))
        self.assertEqual(summary['open'],{})
        self.assertEqual(summary['finished'],1)

    def test_technical_withdrawal_requires_diagnosis(self):
        self.send('T21','start','candidate','review','finish')
        event=dict(self.form('T21','withdraw'),analyst='Astra Medium',cause='regression',change='fix',
                   exitCheck='test',diagnosis='diagnosis.txt')
        diagnosis=self.root/'diagnosis.txt'
        diagnosis.write_text('regression T21 '+'a'*40)
        with self.assertRaises(ValueError):
            self.log(dict(event))
        diagnosis.write_text('regression T21 '+'b'*40)
        self.log(event)
        self.assertIn('T21',self.replay().report(self.tick)['eligible'])

    def test_mandatory_cycle_across_restart(self):
        for k in ('T21','T25','T29'):
            self.send(k,'start','candidate')
        for k in ('T21','T25','T29'):
            self.assertFalse(self.replay().pending)
            self.send(k,'review','finish')
        q=self.replay()
        self.assertEqual(q.pending,dict(task='T29',kind='optimize',actor='Astra Medium',
                                       window=['T21','T25','T29'],count=3))
        self.assertIn('"metrics"',agents.request(q,'optimize','T29')[1])
        self.send('T26','start','candidate','review')
        with self.assertRaises(ValueError):
            self.send('T26','finish')
        for change in (dict(actor='Neon High'),dict(window=[]),dict(action=''),dict(count=6)):
            with self.assertRaises(ValueError):
                self.log(dict(self.form('T29','optimize'),**change))
        self.send('T29','optimize')
        with self.assertRaises(ValueError):
            self.send('T29','optimize')
        self.send('T26','finish')
        self.send('T31','start')
        self.assertIn('reuse image',agents.request(self.replay(),'executor','T31')[1])

    def test_no_unfinished_work(self):
        self.send('T25','start')
        event=self.form('T25','candidate')
        h=json.loads((self.root/event['handoff']).read_text())
        for change in (dict(deferred=['later']),dict(deferred=None),dict(CANDIDATE_SHA='f'*40),
                       dict(profiles=[]),dict(tests={}),dict(inclusion='ancestor'),dict(inclusion='pending'),
                       dict(upstreamMain=''),dict(tests={'store':dict(count=0,result='pass')})):
            with self.subTest(change=change),self.assertRaises(ValueError):
                (self.root/event['handoff']).write_text(json.dumps(dict(h,**change)))
                self.log(deepcopy(event))
        self.send('T25','candidate','review')
        with self.assertRaises(ValueError):
            self.log(dict(self.form('T25','finish'),deferred=['later']))
        (self.root/event['handoff']).write_text('changed')
        with self.assertRaisesRegex(ValueError,'handoff'):
            self.replay()

    def test_owner_approval_and_regression(self):
        with self.assertRaises(ValueError):
            self.log(dict(self.form('T20','start'),ownerApproval=''))
        with self.assertRaises(ValueError):
            self.log(dict(self.form('T20','start'),base='d'*40))
        self.send('T20','start','candidate','review','finish')
        self.send('T23','start','candidate','review','finish')
        self.send('T29','start')
        e=self.form('T20','withdraw')
        self.assertEqual(e['affected'],['T20','T23'])
        e.update(cause='changed contract',ownerDecision='withdraw.txt')
        (self.root/e['ownerDecision']).write_text('withdraw T20 '+'b'*40)
        with self.assertRaises(ValueError):
            self.log(dict(e,affected=['T20']))
        self.log(e)
        q=self.replay()
        self.assertEqual(set(q.rows),{'T29'})
        self.assertIn('T20',q.report(self.tick)['eligible'])
        self.assertNotIn('T23',q.report(self.tick)['eligible'])
        with self.assertRaises(ValueError):
            self.send('T20','start')
        self.log(dict(self.form('T20','start'),base='d'*40))
        self.assertEqual(self.replay().rows['T20']['revision'],2)
        with self.assertRaisesRegex(ValueError,'отозванный кандидат'):
            self.send('T20','candidate')

    def test_internal_measurements(self):
        rows={'T43':dict(release=dict(product='a'*40,cms='b'*64,store='c'*64))}
        for k,bad in {
            'T44':dict(browserSites=1,wrongTargets=1,release=rows['T43']['release']|{'cms':'d'*64}),
            'T45':dict(rtoSeconds=1801,writePauseSeconds=121,physicalPitr=False,
                       lostOrders=1,newPosts=1,openTickets=1)
        }.items():
            event=dict(task=k,base='a'*40,candidate='b'*40,round=1)
            rows[k]={}
            h=self.handoff(event)
            w2.check_handoff(self.root,event,rows,True)
            for field,value in bad.items():
                with self.subTest(field=field),self.assertRaises(ValueError):
                    (self.root/event['handoff']).write_text(json.dumps(dict(h,**{field:value})))
                    w2.check_handoff(self.root,event,rows,True)

    def test_every_task_through_final(self):
        for group in w2.GROUPS.values():
            for k in group:
                self.assertIn(k,self.replay().report(self.tick)['eligible'])
                self.send(k,'start','candidate')
            batch,_=agents.request(self.replay(),'review',group[0])
            self.assertEqual(batch,group)
            forms=[self.form(k,'review') for k in batch]
            for e in forms:
                self.log(e)
            for k in group:
                self.send(k,'finish')
                q=self.replay()
                self.assertFalse(q.report(self.tick)['complete'])
                self.assertEqual(bool(q.pending),len(q.finished)%3==0)
                if q.pending:
                    self.assertEqual(q.pending['window'],q.finished[-3:])
                    self.assertEqual(q.pending['actor'],'Astra Medium')
                    self.send(k,'optimize')
        q=self.replay()
        self.assertEqual(q.finished[-1],w2.FINAL)
        self.assertEqual(set(q.finished),set(w2.TASKS))
        self.assertFalse(q.pending)
        self.assertFalse(q.report(self.tick)['eligible'])
        self.assertEqual(q.report(self.tick)['remaining'],[])
        self.assertTrue(q.report(self.tick)['technicalComplete'])
        self.assertFalse(q.report(self.tick)['complete'])
        events=[json.loads(line)['kind'] for line in (self.root/'events.jsonl').read_text().splitlines()]
        self.assertEqual((events.count('retro'),events.count('optimize')),(0,9))
        e=self.form('T46','accept')
        with self.assertRaises(ValueError):
            self.log(dict(e))
        e['ownerAcceptance']='owner.txt'
        acceptance=self.root/'owner.txt'
        acceptance.write_text('approved T46 '+'a'*40)
        with self.assertRaises(ValueError):
            self.log(dict(e))
        acceptance.write_text('approved T46 '+e['candidate'])
        self.log(e)
        self.assertTrue(self.replay().report(self.tick)['complete'])


if __name__=='__main__':
    unittest.main(verbosity=2)
