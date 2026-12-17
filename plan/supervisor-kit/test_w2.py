"""Проверки плана W2. Все события синтетические, журнал только в TemporaryDirectory."""
from copy import deepcopy
from graphlib import CycleError
import json
from pathlib import Path
import re
import subprocess
import tempfile
import unittest
from unittest.mock import patch

import packets
import w1
import w2


class Documents(unittest.TestCase):
    def test_complete_graph(self):
        roots = {k for k,t in w2.TASKS.items() if not t['startAfter']}
        self.assertEqual(roots, {'T20','T21','T25','T29'})
        self.assertEqual([k for k,t in w2.TASKS.items() if not t['feeds']],['T46'])
        self.assertEqual(len(w2.TASKS),27)
        self.assertEqual({k for k,t in w2.OPS.items() if t['executor']=='Hydrogen'},{'T29'})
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

    def test_forbidden_assignments(self):
        for bad in [dict(reviewer='Hydrogen'),dict(reviewer='Neon'),dict(executor='Hydrogen'),dict(slot='pool')]:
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
                self.assertTrue(prompt.startswith(op['reviewer' if role=='review' else 'executor']+' High'))
            for role,model in w2.POST.items():
                self.assertTrue(w2.prompt(k,role).startswith(model))
                self.assertNotIn('Hydrogen', model)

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
        path=self.root/k/e['base']/str(e['round'])/'handoff.json'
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
        elif kind=='finish':
            e['integration']='e'*40
        elif kind=='retro':
            e['lesson']='fixture'
        elif kind=='optimize':
            e['result']='fixture'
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
        self.assertEqual(set(self.replay().report(2)['eligible']),{'T29'})
        with self.assertRaises(ValueError):
            self.log(self.form('T29','start'),'SERIAL')
        self.send('T29','start')
        self.assertFalse(self.replay().report(3)['eligible'])
        self.send('T20','candidate','review','finish','retro')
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
        with self.assertRaises(ValueError):
            self.log(dict(self.form('T20','candidate'),candidate='b'*40))
        self.send('T20','candidate')
        self.assertEqual(list(self.form('T20','review')['evidence']['checks']),['N'])
        self.reject('T20')
        self.assertEqual(self.replay().rows['T20']['stage'],'frozen')
        for kind in ('start','candidate','resume','finish','review'):
            with self.assertRaises(ValueError):
                self.send('T20',kind)

    def test_mandatory_cycle_across_restart(self):
        self.send('T20','start','candidate','review','finish')
        self.assertEqual(self.replay().pending,dict(task='T20',kind='retro',actor='Neon Medium'))
        with self.assertRaises(ValueError):
            self.log(dict(self.form('T20','retro'),actor='Astra'))
        with self.assertRaises(ValueError):
            self.send('T25','start')
        self.send('T20','retro')
        self.send('T25','start','candidate','review','finish','retro')
        self.assertEqual(self.replay().pending,dict(task='T25',kind='optimize',actor='Neon High'))
        with self.assertRaises(ValueError):
            self.send('T21','start')
        with self.assertRaises(ValueError):
            self.send('T20','optimize')
        self.send('T25','optimize')
        self.assertIn('T21',self.replay().report(self.tick)['eligible'])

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
        self.send('T20','start','candidate','review','finish','retro')
        self.send('T23','start','candidate','review','finish','retro','optimize')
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
        for _ in w2.TASKS:
            k=self.replay().report(self.tick)['eligible'][0]
            self.send(k,'start','candidate','review')
            e=self.form(k,'finish')
            if k==w2.FINAL:
                with self.assertRaises(ValueError):
                    self.log(dict(e))
                e['ownerAcceptance']='owner.txt'
                acceptance=self.root/'owner.txt'
                acceptance.write_text('approved T46 '+'a'*40)
                with self.assertRaises(ValueError):
                    self.log(dict(e))
                acceptance.write_text('approved T46 '+e['candidate'])
            self.log(e)
            self.assertFalse(self.replay().report(self.tick)['complete'])
            self.send(k,'retro')
            if self.replay().pending:
                self.send(k,'optimize')
        q=self.replay()
        self.assertEqual(q.finished[-1],w2.FINAL)
        self.assertEqual(set(q.finished),set(w2.TASKS))
        self.assertFalse(q.pending)
        self.assertFalse(q.report(self.tick)['eligible'])
        self.assertTrue(q.report(self.tick)['complete'])
        self.assertEqual(q.report(self.tick)['remaining'],[])
        events=[json.loads(line)['kind'] for line in (self.root/'events.jsonl').read_text().splitlines()]
        self.assertEqual((events.count('retro'),events.count('optimize')),(27,13))


if __name__=='__main__':
    unittest.main(verbosity=2)
