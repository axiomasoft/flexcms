"""Проверка очереди W1. Только журнал координации, без git, агентов и тестов продукта."""
import json
import re
from packets import OPS, TASKS, KEYS, FAMILIES, digest, criteria, require, sha


def remaining(k):
    return 1+max((remaining(child) for child in TASKS[k]['feeds']),default=0)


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


def check_proof(directory, e, r, ids):
    p = read_proof(directory, e['proof'])
    for k in ('task','repo','base','brief','candidate','round','actor','stamp'):
        require(p[k]==e[k], 'доказательство не соответствует '+k)
    checks = p['checks']
    require(isinstance(checks,dict) and set(ids)<=set(checks)<=set(KEYS),'покрыть условия '+','.join(sorted(ids)))
    for k,c in checks.items():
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
    def __init__(self, directory):
        self.directory = directory
        self.rows = {}
        self.finished = []
        self.now = 0

    def stale(self):
        old=set()
        for k,r in self.rows.items():
            try:
                if digest(k)!=r['brief']:
                    old.add(k)
            except (ValueError,OSError):
                old.add(k)
        while True:
            new=old|{k for k,r in self.rows.items() if set(r['inputs']) & old}
            if new==old:
                return old
            old=new

    def inputs(self, k):
        return {d:self.rows[d]['candidate'] for d in TASKS[k]['startAfter']
                if d in self.rows and self.rows[d]['stage']=='done'}

    def free(self, k, slot):
        return not any(t!=k and (r['slot']!='light')==(slot!='light') for t,r in self.rows.items()
                       if r['stage'] in ('active','review','fix'))

    def available(self, k, stale, slot=None):
        if k in self.rows or set(TASKS[k]['startAfter']) & stale:
            return False
        if set(self.inputs(k))!=set(TASKS[k]['startAfter']):
            return False
        return self.free(k,slot or OPS[k]['slot'])

    def apply(self, e, fresh=False):
        k,kind=e['task'],e['kind']
        o=OPS[k]
        require(type(e['at']) is int and e['at']>=self.now, 'нарушен порядок событий')
        self.now=e['at']
        if kind=='start':
            require(self.available(k, self.stale() if fresh else set(), e['slot']),k+' занят, нет ресурса или входа')
            require(e['actor']==e['executor'] and e['repo']=='flexcms','назначение или репозиторий')
            require(FAMILIES[e['executor']]==e['reviewer'],'пара моделей')
            require(not fresh or all(e[x]==o[x] for x in ('executor','reviewer','slot')),'не то назначение')
            require(e['inputs']==self.inputs(k),'привязка входов')
            require(not fresh or (digest(k)==e['brief'] and criteria(k)==e['criteria']), 'изменилась выдача')
            self.rows[k]=dict(task=k,repo=e['repo'],base=get_hash(e['base'],40),brief=get_hash(e['brief']),
                         executor=e['executor'],reviewer=e['reviewer'],slot=e['slot'],criteria=get_hash(e['criteria']),
                         corrections=0,revision=1,
                         stage='active',round=1,inputs=e['inputs'],last=self.now,seq=1,signals=[],seen=set())
            return
        r=self.rows[k]
        require(not fresh or kind in ('rebaseline','reopen') or k not in self.stale(),k+' требуется сверка новой версии')
        require(e['stamp']==stamp(r),k+' устаревшее состояние')
        require(all(e[f]==r[f] for f in ('repo','base','brief','round')), 'поменялись база, пакет или раунд')
        stage=r['stage']
        worker=r['reviewer'] if stage=='review' else r['executor']
        if kind in ('rebaseline','reopen'):
            require(e['actor']=='dispatcher' and get_hash(e['newBrief'])!=r['brief'],'нужна новая выдача')
            filled(e,['cause'])
            if fresh:
                require(not (set(r['inputs']) & self.stale()),'сначала сверить предшественников')
                require(e['newBrief']==digest(k) and e['newCriteria']==criteria(k),'сверить обновлённый документ')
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
                require(e['analyst'] in ('Astra','Neon'),'указать диагностику')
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
            if fail and r['signals']==[fail,fail]:
                r.update(stage='frozen' if r['corrections'] else 'paused',previous=stage,reason=fail)
        elif kind=='pause':
            require(stage in ('active','fix','review') and e['actor']=='dispatcher','pause')
            filled(e,['reason'])
            r.update(stage='frozen' if r['corrections'] else 'paused',previous=stage,reason=e['reason'])
        elif kind=='resume':
            require(stage=='paused' and e['actor']=='dispatcher','нельзя перезапустить отклонённое R2')
            filled(e,['cause','change','exitCheck'])
            require(e['analyst'] in ('Astra','Neon'),'нужна независимая диагностика')
            require(r['corrections']==0 and self.free(k,r['slot']),'лимит коррекций или занят слот')
            r.update(stage=r.pop('previous'),signals=[],corrections=1)
        elif kind=='candidate':
            require(stage in ('active','fix') and e['actor']==r['executor'],'только назначенный исполнитель')
            candidate=get_hash(e['candidate'],40)
            require(k=='T14' or candidate!=r['base'],'нет изменений')
            require(candidate!=r.get('candidate') or e['proof']!=r.get('report'),'повтор без нового свидетельства')
            p=check_proof(self.directory,e,r,KEYS)
            if k=='T14':
                require(p['p6']=='passed','нет подтверждения P6')
                filled(p,['composition','ownerReceipt'])
                require(type(p['upstreamChanged']) is bool,'явно указать изменение поставки')
                if p['upstreamChanged']:
                    require(self.rows.get('T02',{}).get('stage')=='done','дождаться исходной проверки DDL')
                    require(not fresh or 'T02' not in self.stale(),'изменилась DDL')
                    filled(p['recheckReceipt'],['T01','T02'])
            if stage=='fix':
                require(set(p['addressed'])==set(r['issues']),'исправить все замечания R1')
                require(isinstance(p['delta'],list) and set(p['delta'])<=set(KEYS),'область регрессии')
                r['focus']=sorted(set(r['issues'].values())|set(p['delta']))
            else:
                r['focus']=list(KEYS)
            r.update(stage='review',candidate=candidate,report=e['proof'],signals=[])
        elif kind=='review':
            require(stage=='review' and e['actor']==r['reviewer'] and e['actor']!='Hydrogen','не тот рецензент')
            require(e['candidate']==r['candidate'],'другой кандидат')
            p=check_proof(self.directory,e,r,r['focus'])
            require(p['report']==r['report'],'проверен другой набор доказательств')
            items=p['findings']
            names=check_findings(items,p['checks'])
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
                r.update(stage='fix',round=2,issues={i['id']:i['criterion'] for i in items})
                if len(names)>=3:
                    r.update(stage='frozen' if r['corrections'] else 'paused',previous='fix',reason='три или больше нарушений R1')
            else:
                r.update(stage='frozen',reason='R2 · разбор причины',unresolved=sorted(names))
        elif kind=='finish':
            require(stage=='approved' and e['actor']=='dispatcher','нет положительного заключения')
            require(e['candidate']==r['candidate'] and e['receipt']==r['receipt'],'другой результат')
            filled(e,['integration','lesson'])
            if k=='T19':
                filled(e,['ownerAcceptance'])
            self.finished.append(k)
            r.update(stage='done')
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
                alerts.append(f'{k} проверить активные процессы и измеримый прогресс')
        tail=self.finished[-3:]
        if sum(self.rows[k]['round']==2 for k in tail)>=2:
            alerts.append('разбор двух повторных ревью в окне '+','.join(tail))
        choices=sorted(TASKS,key=lambda k:(k!='T04',-remaining(k),k))
        return dict(eligible=[k for k in choices if self.available(k,stale)], alerts=alerts,
            rows={k:dict(stage=r['stage'],round=r['round'],revision=r['revision'],stamp=stamp(r),focus=r.get('focus',list(KEYS)),
                         receipt=r.get('receipt'),report=r.get('report'))
                  for k,r in self.rows.items()})

