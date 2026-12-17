"""Переходы журнала W1 и W2. Без запуска процессов и изменения Git."""
import json
import re
from packets import OPS, TASKS, KEYS, FAMILIES, digest, criteria, require, sha


def priorities(tasks):
    # Общие потомки встречаются во многих ветках DAG.
    lengths = {}
    def remaining(k):
        if k not in lengths:
            lengths[k] = 1 + max((remaining(child) for child in tasks[k]['feeds']), default=0)
        return lengths[k]
    return sorted(tasks, key=lambda k: (k != 'T04', -remaining(k), k))


def get_hash(x, size=64):
    require(isinstance(x,str) and re.fullmatch('[a-f0-9]{%d}' % size, x), 'ожидается hash длины '+str(size))
    return x


def filled(record, names):
    for k in names:
        require(isinstance(record.get(k),str) and record[k].strip(), 'нужно значение '+k)


def stamp(row):
    """Связать заключение с точным состоянием, включая журнал доказательств."""
    fields = ['task','repo','base','brief','inputs','stage','round','candidate','report','receipt','seq',
              'criteria','executor','reviewer','slot','corrections','revision']
    return sha(json.dumps([row.get(k) for k in fields],sort_keys=True).encode())


def read_proof(directory, name):
    get_hash(name)
    p = directory / (name+'.json')
    data = p.read_bytes()
    require(sha(data)==name, 'менялось содержимое '+str(p))
    obj = json.loads(data)
    require(isinstance(obj,dict),'ожидается объект JSON')
    return obj


def check_proof(directory, e, r, ids, compact=False):
    p = read_proof(directory, e['proof'])
    for k in ('task','repo','base','brief','candidate','round','actor','stamp'):
        require(p[k]==e[k], 'доказательство не соответствует '+k)
    checks = p['checks']
    require(isinstance(checks,dict) and set(ids)<=set(checks)<=set(KEYS),'покрыть условия '+','.join(sorted(ids)))
    if compact:
        filled(checks, checks)
    else:
        for c in checks.values():
            filled(c, ['step','expected','observed','artifact'])
    return p


def check_findings(items, ids):
    require(isinstance(items,list),'findings должен быть списком')
    names=set()
    for issue in items:
        filled(issue, ['id','criterion','where','repro','expected','observed','fix'])
        require(issue['id'] not in names and issue['criterion'] in ids,'замечание без уникального ID либо вне критериев')
        names.add(issue['id'])
    return names


class Queue:
    def __init__(self, directory, plan=None):
        self.plan = plan
        self.tasks = plan.TASKS if plan else TASKS
        self.ops = plan.OPS if plan else OPS
        self.digest = plan.digest if plan else digest
        self.criteria = plan.criteria if plan else criteria
        self.pending = None
        self.withdrawn = {}
        self.approved_base = None
        self.directory = directory
        self.rows = {}
        self.finished = []
        self.metrics = []
        self.tuning = None
        self.accepted = False
        self.now = 0

    def stale(self):
        old=set()
        for k,r in self.rows.items():
            try:
                if self.digest(k)!=r['brief']:
                    old.add(k)
            except (ValueError,OSError):
                old.add(k)
        while True:
            new=old|{k for k,r in self.rows.items() if set(r['inputs']) & old}
            if new==old:
                return old
            old=new

    def inputs(self, k):
        return {d:self.rows[d]['candidate'] for d in self.tasks[k]['startAfter']
                if d in self.rows and self.rows[d]['stage']=='done'}

    def free(self, k, slot):
        if self.plan:
            # В W2 ограничиваем число авторов. Тяжёлый стенд сериализуется отдельно.
            return sum(t!=k and r['stage'] in ('active','fix') for t,r in self.rows.items())<2
        return not any(t!=k and (r['slot']!='light')==(slot!='light') for t,r in self.rows.items()
                       if r['stage'] in ('active','review','fix'))

    def available(self, k, stale, slot=None):
        if k in self.rows or set(self.tasks[k]['startAfter']) & stale:
            return False
        if set(self.inputs(k))!=set(self.tasks[k]['startAfter']):
            return False
        return self.free(k,slot or self.ops[k]['slot'])

    def apply(self, e, fresh=False):
        k,kind=e['task'],e['kind']
        o=self.ops[k]
        require(type(e['at']) is int and e['at']>=self.now, 'нарушен порядок событий')
        self.now=e['at']
        if self.pending:
            require(kind not in ('finish','accept','withdraw'), 'сначала '+self.pending['kind'])
        if kind=='start':
            require(self.available(k, self.stale() if fresh else set(), e['slot']),k+' занят, нет ресурса или входа')
            require(e['actor']==e['executor'] and e['repo']=='flexcms','назначение или репозиторий')
            if self.plan:
                require(e['executor'] in ('Sol','Astra') and e['reviewer']=='Astra','пара W2')
            else:
                require(FAMILIES[e['executor']]==e['reviewer'],'пара моделей')
            require(not fresh or all(e[x]==o[x] for x in ('executor','reviewer','slot')),'не то назначение')
            require(e['inputs']==self.inputs(k),'привязка входов')
            require(not fresh or (self.digest(k)==e['brief'] and self.criteria(k)==e['criteria']), 'изменилась выдача')
            if self.plan and not self.approved_base:
                self.plan.check_owner(self.directory,e,'ownerApproval',f"approved W2 {e['base']}",fresh)
                self.approved_base=e['base']
            revision=1
            if k in self.withdrawn:
                old,base,_=self.withdrawn[k]
                require(e['base']!=base,'после отзыва нужна новая база')
                revision=old+1
            self.rows[k]=dict(task=k,repo=e['repo'],base=get_hash(e['base'],40),brief=get_hash(e['brief']),
                         executor=e['executor'],reviewer=e['reviewer'],slot=e['slot'],criteria=get_hash(e['criteria']),
                         corrections=0,revision=revision,
                         stage='active',round=1,inputs=e['inputs'],last=self.now,seq=1,signals=[],seen=set(),
                         elapsed={},failures=[])
            return
        r=self.rows[k]
        require(not fresh or kind in ('rebaseline','reopen','withdraw') or k not in self.stale(),k+' требуется сверка новой версии')
        require(e['stamp']==stamp(r),k+' устаревшее состояние')
        require(all(e[f]==r[f] for f in ('repo','base','brief','round')), 'поменялись база, пакет или раунд')
        stage=r['stage']
        if self.plan:
            r['elapsed'][stage]=r['elapsed'].get(stage,0)+self.now-r['last']
        worker=r['reviewer'] if stage=='review' else r['executor']
        if self.plan and kind=='withdraw':
            self.plan.withdraw(self,e,fresh)
            return
        if kind in ('rebaseline','reopen'):
            require(e['actor']=='dispatcher' and get_hash(e['newBrief'])!=r['brief'],'нужна новая выдача')
            filled(e,['cause'])
            if fresh:
                require(not (set(r['inputs']) & self.stale()),'сначала сверить предшественников')
                require(e['newBrief']==self.digest(k) and e['newCriteria']==self.criteria(k),'сверить обновлённый документ')
                require(all(r[x]==o[x] for x in ('executor','reviewer','slot')),'нельзя переназначить активную T')
            if kind=='rebaseline':
                require(stage!='frozen' and r['criteria']==e['newCriteria'],'нельзя заменить критерии')
                require(e['reviewer']==r['reviewer'],'проверка эквивалентности')
                filled(e,['checkReceipt'])
                r.update(brief=e['newBrief'])
            else:
                require(stage=='frozen' and r['criteria']!=e['newCriteria'],'нет новой границы')
                require(self.free(k,r['slot']),'слот занят')
                filled(e,['ownerDecision','scopeChange'])
                if self.plan:
                    self.plan.check_owner(self.directory,e,'ownerDecision',f"reopen {k} {e['newBase']}",fresh)
                require(e['analyst'] in (('Astra Medium',) if self.plan else ('Astra','Neon')),'указать диагностику')
                # Предыдущая редакция и её отрицательное заключение остаются в истории.
                for x in ('candidate','report','receipt','reason','issues','unresolved','focus','previous'):
                    r.pop(x,None)
                r.update(base=get_hash(e['newBase'],40),brief=e['newBrief'],criteria=get_hash(e['newCriteria']),
                         revision=r['revision']+1,stage='active',round=1,corrections=0,signals=[])
        elif kind=='progress':
            require(e['actor']==worker and stage in ('active','fix','review'),'недопустимый сигнал')
            filled(e,['result'])
            mark=get_hash(e['artifact'])
            require(mark not in r['seen'],'повторный сигнал не является прогрессом')
            r['seen'].add(mark)
            fail=e.get('failedCheck','')
            require(isinstance(fail,str),'ожидается имя проверки')
            r['signals']=(r['signals']+[fail])[-2:]
            if self.plan and fail:
                r['failures'].append(fail)
            if fail and r['signals']==[fail,fail]:
                r.update(stage='frozen' if r['corrections'] and not self.plan else 'paused',previous=stage,reason=fail)
        elif kind=='pause':
            require(stage in ('active','fix','review') and e['actor']=='dispatcher','pause')
            filled(e,['reason'])
            r.update(stage='frozen' if r['corrections'] and not self.plan else 'paused',previous=stage,reason=e['reason'])
        elif self.plan and kind=='conflict':
            self.plan.conflict(r,e)
        elif self.plan and kind=='repair':
            require(stage=='needs-fix' and e['actor']=='dispatcher' and self.free(k,r['slot']),
                    'для правки нужен свободный слот и замечания')
            r.update(stage='fix')
        elif kind=='resume':
            require((stage=='paused' or (self.plan and stage=='frozen')) and e['actor']=='dispatcher',
                    'нет технической паузы')
            filled(e,['cause','change','exitCheck'])
            if self.plan:
                require(e['analyst']=='Astra Medium' and e['change']!=r.get('lastChange'),
                        'нужна новая коррекция Astra Medium')
                r.update(lastChange=e['change'],exitCheck=e['exitCheck'])
            else:
                require(e['analyst'] in ('Astra','Neon') and r['corrections']==0,'нужна независимая диагностика')
            require(self.free(k,r['slot']),'занят слот')
            r.update(stage=r.pop('previous'),signals=[],corrections=r['corrections']+1)
        elif kind=='candidate':
            require(stage in ('active','fix') and e['actor']==r['executor'],'только назначенный исполнитель')
            candidate=get_hash(e['candidate'],40)
            if k in self.withdrawn:
                require(candidate!=self.withdrawn[k][2],'отозванный кандидат')
            require(k=='T14' or candidate!=r['base'],'нет изменений')
            require(candidate!=r.get('candidate') or e['proof']!=r.get('report'),'повтор без нового свидетельства')
            p=check_proof(self.directory,e,r,KEYS,bool(self.plan))
            if k=='T14':
                require(p['p6']=='passed','нет подтверждения P6')
                filled(p,['composition','ownerReceipt'])
                require(type(p['upstreamChanged']) is bool,'явно указать изменение поставки')
                if p['upstreamChanged']:
                    require(self.rows.get('T02',{}).get('stage')=='done','дождаться исходной проверки DDL')
                    require(not fresh or 'T02' not in self.stale(),'изменилась DDL')
                    filled(p['recheckReceipt'],['T01','T02'])
            if stage=='fix':
                require(not self.plan or candidate!=r['candidate'], 'R2 требует новый SHA')
                require(set(p['addressed'])==set(r['issues']),'исправить все замечания R1')
                require(isinstance(p['delta'],list) and set(p['delta'])<=set(KEYS),'область регрессии')
                if self.plan and 'integration' in r['issues']:
                    require('S' in p['delta'],'сверить состав после конфликта')
                r['focus']=sorted(set(r['issues'].values())|set(p['delta']))
            else:
                r['focus']=list(KEYS)
            if self.plan:
                self.plan.check_handoff(self.directory,e,self.rows,fresh)
                r['handoff']=e['handoff']
            r.update(stage='review',candidate=candidate,report=e['proof'],signals=[])
        elif kind=='review':
            require(stage=='review' and e['actor']==r['reviewer'] and e['actor']!='Hydrogen','не тот рецензент')
            require(e['candidate']==r['candidate'],'другой кандидат')
            p=check_proof(self.directory,e,r,r['focus'],bool(self.plan))
            require(p['report']==r['report'],'проверен другой набор доказательств')
            items=p['findings']
            names=check_findings(items,p['checks'])
            if self.plan:
                self.plan.check_batch(self,e)
                for item in items:
                    require(item.get('blocking') in ('contract','security','data','tests'), 'вне порога blocking')
            require(p['verdict']==('changes' if names else 'pass'),'статус расходится с замечаниями')
            if r['round']==2:
                require(set(p['rechecked'])==set(r['issues']), 'нет ответа на R1')
                for i in items:
                    if i['id'] not in r['issues']:
                        require(i.get('origin') in ('regression','critical'), 'расширение R2')
                    else:
                        require(i['criterion']==r['issues'][i['id']], 'изменён критерий R1')
            r.update(receipt=e['proof'],signals=[])
            if not names:
                r['stage']='approved'
            elif r['round']==1:
                r.update(stage='needs-fix' if self.plan else 'fix',round=2,issues={i['id']:i['criterion'] for i in items})
                if len(names)>=3:
                    r.update(stage='frozen' if r['corrections'] and not self.plan else 'paused',previous='fix',reason='три или больше нарушений R1')
            else:
                r.update(stage='frozen',reason='R2 · разбор причины',unresolved=sorted(names))
                if self.plan:
                    r.update(previous='fix',issues={i['id']:i['criterion'] for i in items})
        elif kind=='finish':
            require(stage=='approved' and e['actor']=='dispatcher','нет положительного заключения')
            require(e['candidate']==r['candidate'] and e['receipt']==r['receipt'],'другой результат')
            filled(e,['integration'])
            if not self.plan:
                filled(e,['lesson'])
            else:
                get_hash(e['integration'],40)
                require(e.get('deferred',[])==[], 'есть незавершённые обязательства')
            if not self.plan and k=='T19':
                filled(e,['ownerAcceptance'])
            self.finished.append(k)
            if self.plan:
                self.metrics.append(dict(task=k,revision=r['revision'],round=r['round'],seconds=r['elapsed'].copy(),
                                         corrections=r['corrections'],failures=r['failures'][-3:]))
                if len(self.finished)%self.plan.WINDOW==0:
                    self.pending=dict(task=k,kind='optimize',actor=self.plan.POST['optimize'],
                                      window=self.finished[-self.plan.WINDOW:],count=len(self.finished))
            r.update(stage='done')
        elif self.plan and kind=='optimize':
            require(self.pending and all(e.get(x)==v for x,v in self.pending.items()), 'не тот шаг после finish')
            filled(e,['result','action','measure'])
            self.tuning={key:e[key] for key in ('count','result','action','measure')}
            self.pending=None
        elif self.plan and kind=='accept':
            require(k==self.plan.FINAL and stage=='done' and not self.accepted and e['actor']=='dispatcher'
                    and e['candidate']==r['candidate'] and (not fresh or not self.stale()), 'нет итоговой версии')
            self.plan.check_owner(self.directory,e,'ownerAcceptance',f"approved {k} {r['candidate']}",fresh)
            self.accepted=True
        else:
            raise ValueError('неизвестное событие '+kind)
        r.update(seq=r['seq']+1,last=self.now)

    def report(self, now):
        stale=self.stale()
        alerts=[]
        for k,r in self.rows.items():
            stage=r['stage']
            if k in stale or stage in ('paused','frozen'):
                alerts.append(f"{k} STOP "+('изменена база требований' if k in stale else r['reason']))
            elif stage in ('active','review','fix') and now-r['last'] >= (600 if stage=='review' else 900):
                if self.plan and stage=='review' and self.plan.review_batch(self,k)['waiting']:
                    continue
                alerts.append(f'{k} проверить активные процессы и измеримый прогресс')
        tail=[k for k in self.finished if k in self.rows][-3:]
        if not self.plan and sum(self.rows[k]['round']==2 for k in tail)>=2:
            alerts.append('разбор двух повторных ревью в окне '+','.join(tail))
        choices=priorities(self.tasks)
        wave = {}
        if self.plan:
            choices=[k for group in self.plan.GROUPS.values() for k in group]
            remaining = [k for k in choices if self.rows.get(k,{}).get('stage')!='done' or k in stale]
            ready=not remaining and not self.pending
            wave = dict(pending=self.pending,remaining=remaining,approvedBase=self.approved_base,
                        technicalComplete=ready,complete=ready and self.accepted,**self.plan.status(self))
        return dict(**wave,
            eligible=[k for k in choices if self.available(k,stale)], alerts=alerts,
            rows={k:dict(stage=r['stage'],round=r['round'],revision=r['revision'],stamp=stamp(r),focus=r.get('focus',list(KEYS)),
                         receipt=r.get('receipt'),report=r.get('report'))
                  for k,r in self.rows.items()})

