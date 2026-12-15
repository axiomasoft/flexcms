"""Только искусственные события в TemporaryDirectory. Тестов FlexCMS тут нет."""
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

from packets import OPS, TASKS, digest, make, prompt, experiment_text, section_text, W, PLAN
from w1 import pressure, disks, replay, skeleton, record, sample


class Run(unittest.TestCase):
    def setUp(self):
        d=tempfile.TemporaryDirectory()
        self.addCleanup(d.cleanup)
        self.root=Path(d.name)
        (self.root/'volumes.json').write_text(json.dumps([{'path':d.name}]))
        self.tick=1000

    def q(self):
        return replay(self.root)

    def form(self,kind,k='T01'):
        e=skeleton(self.q(),k,kind)
        if kind=='start':
            e['base']='a'*40
        if kind in ('candidate','review'):
            p=e['evidence']
            for row in p['checks'].values():
                row.update(step='synthetic',expected='A',observed='A',artifact='trace.md')
            if kind=='candidate':
                e['candidate']='b'*40 if e['round']==1 else 'c'*40
                if k=='T14':
                    p.update(p6='passed',composition='fixture',ownerReceipt='fixture',upstreamChanged=False)
            else:
                p['verdict']='pass'
        if kind=='finish':
            e.update(integration='observed SHA',lesson='fixture')
            if k=='T19':
                e['ownerAcceptance']='fixture'
        return e

    def log(self,e,mode='OK'):
        self.tick+=1
        record(self.root,self.q(),e,self.tick,mode)

    def reject(self,k='T01',criterion='N'):
        e=self.form('review',k)
        e['evidence'].update(verdict='changes',findings=[
            dict(id='F1',criterion=criterion,where='test:1',repro='case',expected='A',observed='B',fix='preserve A')])
        self.log(e)

    def complete(self,k='T01',second=False):
        for kind in ('start','candidate'):
            self.log(self.form(kind,k))
        if second:
            self.reject(k)
            self.log(self.form('candidate',k))
        for kind in ('review','finish'):
            self.log(self.form(kind,k))

    def test_graph(self):
        self.assertEqual(self.q().report(0)['eligible'],['T01'])
        with self.assertRaises(ValueError):
            self.log(self.form('start','T04'))
        self.complete()
        self.assertEqual(self.q().report(self.tick)['eligible'],['T04','T02','T08','T05'])
        self.log(self.form('start','T04'))
        self.assertEqual(self.q().report(self.tick)['eligible'],['T08'])
        with self.assertRaises(ValueError):
            self.log(self.form('start','T08'),'SERIAL')

    def test_roles(self):
        for k,r in OPS.items():
            self.assertNotEqual(r['reviewer'],'Hydrogen')
            self.assertNotEqual(r['reviewer'],r['executor'])
        self.log(self.form('start'))
        self.log(self.form('candidate'))
        for name,value in [('actor','Hydrogen'),('actor','Astra'),('candidate','d'*40),
                           ('stamp','1'*64),('brief','2'*64),('base','3'*40),('repo','commerz')]:
            e=self.form('review')
            e[name]=value
            with self.assertRaises(ValueError):
                self.log(e)
        e=self.form('review')
        e['evidence']['checks'].pop('X')
        with self.assertRaises(ValueError):
            self.log(e)
        self.log(self.form('review'))
        e=self.form('finish')
        e['candidate']='d'*40
        with self.assertRaises(ValueError):
            self.log(e)

    def test_r2_no_third(self):
        self.log(self.form('start'))
        self.log(self.form('candidate'))
        self.reject()
        e=self.form('candidate')
        e['evidence']['delta']=['I']
        self.log(e)
        self.assertEqual(set(self.form('review')['evidence']['checks']),{'I','N'})
        self.reject()
        self.assertEqual(self.q().rows['T01']['stage'],'frozen')
        for action in ('resume','start','candidate','review','finish'):
            with self.assertRaises(ValueError):
                self.log(self.form(action))
        with self.assertRaises(KeyError):
            self.form('start','T01b')

    def test_bad_evidence(self):
        self.log(self.form('start'))
        e=self.form('candidate')
        e['evidence']['checks']['X']['observed']=''
        with self.assertRaises(ValueError):
            self.log(e)
        self.log(self.form('candidate'))
        name=self.q().rows['T01']['report']
        (self.root/(name+'.json')).write_text('{}')
        with self.assertRaises(ValueError):
            self.q()

    def test_heartbeat(self):
        self.log(self.form('start'))
        self.assertTrue(self.q().report(self.tick+900)['alerts'])
        for n in ('a','b'):
            e=self.form('progress')
            e.update(artifact=n*64,result='case failed',failedCheck='case')
            self.log(e)
        self.assertEqual(self.q().rows['T01']['stage'],'paused')
        e=self.form('resume')
        e.update(change='pin fixture',cause='input',exitCheck='case')
        self.log(e)
        self.log(self.form('candidate'))
        self.assertTrue(self.q().report(self.tick+600)['alerts'])
        self.assertFalse(self.q().report(self.tick+599)['alerts'])

    def test_modes(self):
        self.assertEqual([pressure(x,200000) for x in (17,18,19.5,20,29,30)],
                         ['STOP','HOLD','HOLD','SERIAL','SERIAL','OK'])
        self.assertEqual(pressure(21,200000,True),'STOP')
        self.assertEqual(pressure(22,200000,True),'SERIAL')
        self.assertEqual(pressure(50,49999),'STOP')
        self.assertEqual(pressure(50,None),'OK')
        dev=list(disks([dict(path=self.root,reserve=1),dict(path=self.root,reserve=2)]).values())
        self.assertEqual(len(dev),1)
        self.assertEqual(dev[0]['reserve'],3)
        for mode in ('HOLD','STOP'):
            with self.assertRaises(ValueError):
                self.log(self.form('start'),mode)

    def test_all_19(self):
        for k in TASKS:
            self.complete(k,second=k in ('T02','T04'))
            if k=='T04':
                self.assertTrue(self.q().report(self.tick)['alerts'])
        self.assertTrue(all(r['stage']=='done' for r in self.q().rows.values()))
        self.assertEqual(len(self.q().rows),19)

    def test_prompts(self):
        for k in TASKS:
            for role in ('executor','review','diagnose','retro','scout'):
                data=prompt(k,role)
                self.assertIn(digest(k),data)
                self.assertEqual(make(k) in data,role in ('executor','review'))

    def test_stale_is_local(self):
        self.complete()
        self.complete('T04')
        with patch('flow.digest',side_effect=lambda k:'f'*64 if k=='T04' else digest(k)):
            r=self.q().report(self.tick)
            self.assertEqual(r['eligible'],['T02','T08','T05'])
            self.assertTrue(r['alerts'])

    def test_digest_and_time(self):
        self.log(self.form('start'))
        e=self.form('progress')
        e.update(artifact='a'*64,result='evidence')
        self.log(e)
        with self.assertRaises(ValueError):
            self.log(e)
        with self.assertRaises(ValueError):
            self.log(dict(e,stamp=self.form('progress')['stamp']))

    def test_early_intervention(self):
        self.log(self.form('start'))
        self.log(self.form('candidate'))
        e=self.form('review')
        e['evidence'].update(verdict='changes',findings=[
            dict(id=f'F{i}',criterion='N',where=f'test:{i}',repro='case',expected='A',
                 observed='B',fix='preserve A') for i in range(3)])
        self.log(e)
        self.assertEqual(self.q().rows['T01']['stage'],'paused')
        with self.assertRaises(ValueError):
            self.log(self.form('candidate'))
        e=self.form('resume')
        e.update(cause='input',change='pin',exitCheck='case')
        with self.assertRaises(ValueError):
            self.log(dict(e,analyst='Hydrogen'))
        self.log(e)
        self.assertEqual(self.q().rows['T01']['round'],2)

    def test_disk_latch_survives_restart(self):
        def fake(space):
            return type('Fs',(),dict(f_bavail=space,f_frsize=2**30,f_favail=200000,f_files=400000))
        for size,want in [(17,'STOP'),(21,'STOP'),(22,'SERIAL'),(31,'OK')]:
            with patch('w1.os.statvfs',return_value=fake(size)):
                self.assertEqual(sample(self.root)[0],want)

    def test_same_failure_after_resume(self):
        self.log(self.form('start'))
        for n in ('a','b','c','d'):
            e=self.form('progress')
            e.update(artifact=n*64,result='case failed',failedCheck='case')
            self.log(e)
            if n=='b':
                e=self.form('resume')
                e.update(cause='input',change='pin',exitCheck='case')
                self.log(e)
        self.assertEqual(self.q().rows['T01']['stage'],'frozen')

    def test_scoped_rebaseline(self):
        body=(W/'experiments.md').read_text()
        other=body.replace('## P6','P6 changes\n## P6')
        self.assertEqual(experiment_text(body,'P1'),experiment_text(other,'P1'))
        self.assertNotEqual(experiment_text(body,'P6'),experiment_text(other,'P6'))
        classes=(PLAN/OPS['T08']['read']).read_text()
        changed=classes.replace('## CMS Content · T09','## CMS Content · T09\nT09 changes')
        self.assertEqual(section_text(classes,OPS['T08']['section']),section_text(changed,OPS['T08']['section']))
        self.assertNotEqual(section_text(classes,OPS['T09']['section']),section_text(changed,OPS['T09']['section']))
        self.complete()
        e=self.form('rebaseline')
        e.update(cause='P1 footnote',newBrief='6'*64,checkReceipt='reviewer-verified')
        with patch('flow.digest',return_value='6'*64):
            self.assertFalse(self.q().report(self.tick)['eligible'])
            with self.assertRaises(ValueError):
                self.log(dict(e,newCriteria='5'*64))
            self.log(e)
            self.assertIn('T04',self.q().report(self.tick)['eligible'])
            self.assertEqual(self.q().rows['T01']['stage'],'done')

    def test_correction_once_and_owner_change(self):
        self.log(self.form('start'))
        for i in range(2):
            self.log(dict(self.form('pause'),reason='different'+str(i)))
            e=dict(self.form('resume'),cause='fixture',change='pin',exitCheck='case')
            if not i:
                self.log(e)
            else:
                with self.assertRaises(ValueError):
                    self.log(e)
        e=dict(self.form('reopen'),cause='fixture',newBase='d'*40,scopeChange='scope v2',ownerDecision='O1')
        with self.assertRaises(ValueError):
            self.log(e)
        e.update(newBrief='7'*64,newCriteria='8'*64)
        with patch('flow.digest',return_value='7'*64),patch('flow.criteria',return_value='8'*64):
            with self.assertRaises(ValueError):
                self.log(dict(e,ownerDecision=''))
            self.log(e)
        r=self.q().rows['T01']
        self.assertEqual((r['revision'],r['stage'],r['round']),(2,'active',1))

    def test_snapshot_roster(self):
        self.complete()
        with patch.dict(OPS['T01'],executor='Neon',reviewer='Astra'):
            r=self.q().rows['T01']
            self.assertEqual((r['executor'],r['reviewer']),('Astra','Neon'))
            self.assertEqual(self.q().stale(),{'T01'})

    def test_independent_r2(self):
        self.log(self.form('start'))
        self.log(self.form('candidate'))
        self.reject()
        self.log(self.form('candidate'))
        e=self.form('review')
        p=e['evidence']
        p.update(verdict='changes',findings=[dict(id='F2',criterion='S',where='test:1',origin='critical',
                repro='case',expected='A',observed='B',fix='preserve A')])
        with self.assertRaises(ValueError):
            self.log(dict(e))
        p['checks']['S']=dict(step='case',expected='A',observed='B',artifact='trace.md')
        self.log(e)
        self.assertEqual(self.q().rows['T01']['stage'],'frozen')

    def test_commerz_handoff(self):
        for k in ('T01','T04','T02'):
            self.complete(k)
        self.log(self.form('start','T14'))
        e=self.form('candidate','T14')
        p=e['evidence']
        p.update(upstreamChanged=True)
        for gaps in ({},{'T01':'profiles'},{'T02':'DDL'}):
            p['recheckReceipt']=gaps
            with self.assertRaises((ValueError,KeyError)):
                self.log(dict(e))
        p['recheckReceipt']={'T01':'profiles','T02':'DDL'}
        self.log(e)
        self.assertEqual(self.q().rows['T14']['stage'],'review')

    def test_unbounded_inodes(self):
        fs=type('Fs',(),dict(f_bavail=40,f_frsize=2**30,f_favail=0,f_files=0))
        with patch('w1.os.statvfs',return_value=fs):
            mode,rows=sample(self.root)
            self.assertEqual(mode,'OK')
            self.assertTrue(all(m['inodes'] is None for m in rows.values()))


if __name__=='__main__':
    unittest.main(verbosity=2)

