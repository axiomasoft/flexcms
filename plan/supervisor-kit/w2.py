"""W2. Назначения, DAG, общее задание и отдельный журнал. Запуска продукта здесь нет."""
import json
from pathlib import Path
import re
import sys
from graphlib import TopologicalSorter
from urllib.parse import unquote

import w1
from flow import filled, get_hash
from packets import PLAN, P, KEYS, MAX_BYTES, require, sha, section_text

W = P / 'wave2'
ROSTER = W / 'WAVE2-ORCHESTRATOR-AND-ROSTER.md'
EXECUTION = P / 'WAVE2-EXECUTION-PROMPT.md'
ROLES = PLAN / 'supervisor-kit' / 'roles-w2.md'
FINAL = 'T46'
BASE = '76c7daa7610bbbce15963e6a237370da2b8ebdf8'
POST = {'optimize': 'Astra Medium', 'scout': 'Hydrogen Low', 'diagnose': 'Astra Medium'}
MODELS = {'Sol':'gpt-6.1-sol', 'Astra':'gpt-6.3-astra', 'Hydrogen':'gemini-4-hydrogen-low'}
WINDOW = 3


def unique(pairs):
    result = {}
    for k, v in pairs:
        require(k not in result, 'повтор ключа '+k)
        result[k] = v
    return result


def graph(ops, outside=None, groups=None):
    outside = OUTSIDE if outside is None else outside
    groups = GROUPS if groups is None else groups
    require(set(ops) == {f'T{i}' for i in range(20, 47)}, 'ожидаются T20–T46')
    tasks = {k: dict(o, feeds=[]) for k, o in ops.items()}
    covered = set()
    tests = set()
    for k, o in ops.items():
        require(o['executor'] in ('Astra','Sol') and o['reviewer']=='Astra'
                and o['effort'] in ('medium','high'), k+' назначение W2')
        require(o['slot'] in ('light','pg','build','recovery'), k+' слот')
        require(o['profiles'] and set(o['profiles']) <= {'cms','store','studio'}, k+' профили')
        test = o['plannedTest']
        require(o['title'].strip() and re.fullmatch('[A-Z][A-Za-z0-9]+Test',test)
                and test not in tests, k+' тест')
        tests.add(test)
        for group, allowed in [('contracts',{f'C{i}' for i in range(1,11)}),
                               ('journeys',{f'J{i}' for i in range(1,9)})]:
            require(o[group] and set(o[group]) <= allowed, k+' '+group)
        require(k==FINAL or o['backlog'], k+' нет связи с бэклогом')
        covered.update(o['backlog'])
        deps = o['startAfter']
        require(isinstance(deps,list) and len(deps)==len(set(deps)) and set(deps)<=ops.keys(), k+' зависимости')
        for parent in deps:
            tasks[parent]['feeds'].append(k)
    require(not covered.intersection(outside) and covered.union(outside)=={f'W2-{i:02}' for i in range(1,21)},
            'для каждого намерения нужен один статус')
    require(ops['T44']['startAfter']==ops['T45']['startAfter']==['T43']
            and set(ops[FINAL]['startAfter'])=={'T44','T45'}, 'одна пара для приёмки')
    TopologicalSorter({k:t['startAfter'] for k,t in tasks.items()}).prepare()
    seen=set()
    for name, members in groups.items():
        require(isinstance(members,list) and 1<=len(members)<=3 and len(set(members))==len(members)
                and set(members)<=tasks.keys()-seen, name+' состав ревью')
        for k in members:
            require(set(tasks[k]['startAfter'])<=seen, k+' вход должен пройти более раннее ревью')
            tasks[k]['group']=name
        seen.update(members)
    require(seen==tasks.keys(), 'каждой T нужна группа ревью')
    require([k for k,t in tasks.items() if not t['feeds']]==[FINAL], 'все пути должны вести в '+FINAL)
    require(tasks[FINAL]['slot']=='recovery', 'итог требует recovery')
    return tasks


def load():
    data = json.loads((W/'operations.v1.json').read_text(), object_pairs_hook=unique)
    require((data['version'],data['wave'],data['base'])==(1,2,BASE), 'база W2')
    require(data['scope']=='internal-test-only','только внутреннее тестирование')
    outside=set(data['outside'])
    require(len(outside)==len(data['outside']), 'повтор исключённого направления')
    groups=data['reviewGroups']
    return data['tasks'], graph(data['tasks'],outside,groups), outside, groups


def actor(k, role):
    if role in POST:
        return POST[role]
    op=OPS[k]
    return op['executor']+' '+op['effort'].title() if role=='executor' else op['reviewer']+' High'


def review_batch(q,k):
    """В один контекст попадают только ожидающие кандидаты одного раунда."""
    group=TASKS[k]['group']
    members=GROUPS[group]
    rnd=q.rows[k]['round']
    ready={t:q.rows[t]['report'] for t in members if t in q.rows
           and q.rows[t]['stage']=='review' and q.rows[t]['round']==rnd}
    waiting=[t for t in members if t not in q.rows or q.rows[t]['stage']=='active'] if rnd==1 else []
    return dict(group=group,round=rnd,batch=ready,waiting=waiting)


def check_batch(q,e):
    k=e['task']
    batch=e['batch']
    require(isinstance(batch,dict) and k in batch and set(batch)<=set(GROUPS[TASKS[k]['group']]),
            'кандидат вне группы ревью')
    for t,report in batch.items():
        require(report==q.rows[t].get('report'), 'другая версия в группе '+t)
    if e['round']==1:
        current=review_batch(q,k)
        if current['waiting'] or not current['batch'].keys()<=batch.keys():
            filled(e,['splitReason'])


def status(q):
    batches={}
    for k,r in q.rows.items():
        if r['stage']=='review':
            key=(TASKS[k]['group'],r['round'])
            batches[key]=review_batch(q,k)
    return dict(reviews=list(batches.values()),finished=len(q.finished),lastThree=q.metrics[-WINDOW:],
                optimization=q.tuning,repairs=[k for k,r in q.rows.items() if r['stage']=='needs-fix'
                                               and q.free(k,r['slot'])])


def compact(report):
    view={key:report[key] for key in ('mode','eligible','repairs','alerts','pending','finished',
                                      'technicalComplete','complete')}
    view['reviews']=[dict(item,batch=list(item['batch'])) for item in report['reviews']]
    view['open']={k:r['stage'] for k,r in report['rows'].items() if r['stage']!='done'}
    return view


def conflict(r,e):
    """Отменить допуск к интеграции. У новых исходников будет своя квитанция."""
    require(r['stage']=='approved' and e['actor']=='dispatcher' and e['analyst']=='Astra Medium',
            'сначала pass и разбор конфликта интеграции')
    filled(e,['cause','change','exitCheck'])
    base=get_hash(e['newBase'],40)
    require(base not in (r['base'],r['candidate']), 'нужна новая база интеграции')
    r.update(stage='needs-fix',base=base,round=2,issues={'integration':'I'},
             lastChange=e['change'],exitCheck=e['exitCheck'],corrections=r['corrections']+1)


def validate_state(state):
    old = (Path.home()/'.local/state/flexcms/w1').resolve()
    require(state.name=='w2' and old not in (state,*state.parents), 'отдельный каталог w2 вне W1')
    require(not (state/'runs').is_symlink(), 'каталог процессов должен принадлежать W2')
    for name in ('queue.lock','stand.lock','volumes.json','disk-hold.json','events.jsonl'):
        path = state/name
        require(not path.is_symlink() and (not path.exists() or path.stat().st_nlink==1),
                'не разделять файлы состояния '+name)


def evidence_file(state, event, name, path, fresh):
    """Проверить исходный файл и закрепить его отпечаток в событии при первой записи."""
    require(isinstance(path, str) and not Path(path).is_absolute(), name+' нужен путь внутри W2_STATE')
    source = (state/path).resolve(strict=True)
    require(state in source.parents and source.is_file(), name+' вне каталога W2')
    data = source.read_bytes()
    require(data.strip(), name+' пустой файл')
    key = name+'Sha256'
    if fresh:
        event[key] = sha(data)
    require(event.get(key)==sha(data), name+' изменён после записи')
    return data


def check_handoff(state, event, rows, fresh):
    k = event['task']
    filled(event, ['handoff'])
    data = evidence_file(state, event, 'handoff', event['handoff'], fresh)
    h = json.loads(data, object_pairs_hook=unique)
    require(isinstance(h,dict) and h.get('deferred') == [], k+' нужен пустой deferred')
    require((h.get('BASE_SHA'),h.get('CANDIDATE_SHA'))==(event['base'],event['candidate']),
            k+' handoff другой версии')
    require(h.get('profiles')==OPS[k]['profiles'] and isinstance(h.get('tests'),dict)
            and set(h['tests'])==set(h['profiles']), k+' нужны результаты каждого профиля')
    for test in h['tests'].values():
        require(isinstance(test,dict) and type(test.get('count')) is int and test['count']>0
                and test.get('result')=='pass', k+' нет успешного прогона')
        filled(test,['command','log'])
    if k=='T25':
        get_hash(h.get('upstreamMain'),40)
        require(h.get('inclusion') in ('ancestor','squash','diverged','not-merged'), 'не проверен статус P6')
        if h['upstreamMain']=='b67a0dd1953074ee1dee4f1754199313ef2b7b18':
            require(h['inclusion']=='diverged', 'известный срез main не содержит P6')
    if k in ('T43','T44','T45',FINAL):
        release = h.get('release')
        require(isinstance(release,dict), k+' нужна пара T43')
        get_hash(release.get('product'),40)
        for profile in ('cms','store'):
            get_hash(release.get(profile))
        require(release['cms']!=release['store'], 'одинаковые архивы CMS и Store')
        if k!='T43':
            require(release==rows['T43']['release'], k+' другая пара выпусков')
        rows[k]['release']=release
    if k=='T44':
        require(type(h.get('browserSites')) is int and h['browserSites']==2
                and type(h.get('wrongTargets')) is int and h['wrongTargets']==0,
                'T44 нужны два сайта в браузере и 0 ошибочных записей')
    if k=='T45':
        require(type(h.get('rtoSeconds')) is int and 0<h['rtoSeconds']<=1800
                and type(h.get('writePauseSeconds')) is int and 0<=h['writePauseSeconds']<=120,
                'T45 превышен бюджет восстановления на стенде')
        require(h.get('physicalPitr') is True
                and all(type(h.get(f)) is int and h[f]==0 for f in ('lostOrders','newPosts','openTickets')),
                'T45 нужен локальный PITR без потерь, новых POST и открытых билетов')
    if k==FINAL:
        require(all(rows.get(t,{}).get('stage')=='done' for t in TASKS if t!=FINAL)
                and type(h.get('openTickets')) is int and h['openTickets']==0,
                'T46 есть незакрытые задачи или билеты')


def check_owner(state, event, field, decision, fresh):
    filled(event,[field])
    data = evidence_file(state,event,field,event[field],fresh)
    require(decision.encode() in data.splitlines(), 'нет решения владельца для этого SHA')


def affected(rows, k):
    """Только уже выданные потребители, связанные с отзываемым входом."""
    result = {k}
    for name in TopologicalSorter({t:r['inputs'] for t,r in rows.items()}).static_order():
        if result.intersection(rows[name]['inputs']):
            result.add(name)
    return sorted(result)


def withdraw(q, e, fresh):
    k=e['task']
    row=q.rows[k]
    require(not q.pending and e['actor']=='dispatcher' and row['stage']=='done',
            'сначала завершить обязательный цикл принятой задачи')
    filled(e,['cause'])
    scope=affected(q.rows,k)
    require(e['affected']==scope, 'изменился состав потребителей')
    require(all(q.rows[name]['stage']!='frozen' for name in scope), 'сначала решение по frozen')
    if e.get('analyst')=='Astra Medium':
        filled(e,['change','exitCheck'])
        check_owner(q.directory,e,'diagnosis',f"regression {k} {row['candidate']}",fresh)
    else:
        check_owner(q.directory,e,'ownerDecision',f"withdraw {k} {row['candidate']}",fresh)
    q.accepted=False
    for name in scope:
        old=q.rows.pop(name)
        q.withdrawn[name]=(old['revision'],old['base'],old.get('candidate'))


def source(k):
    return W/'tasks'/f'{k}.md'


def validate_task(k, body):
    require(body.startswith(f"# {k} · {OPS[k]['title']}\n"), k+' заголовок')
    for field in ('Опора W1','Вход','Запись','Выход'):
        require(len(re.findall(r'^\*\*'+field+r'\.\*\* \S.+$', body, re.M))==1, k+' '+field)
    require(re.search(r'^\*\*Опора W1\.\*\* .*\]\(\.\./\.\./\.\./\.\./', body, re.M)
            and '\n1. ' in body and '\n2. ' in body, k+' код и шаги')
    require(f"tests/Acceptance/Wave2/{OPS[k]['plannedTest']}.php" in body, k+' путь теста')
    rows = re.findall(r'^- \*\*([A-Z])\*\* (.+)$', body, re.M)
    require(tuple(x for x,_ in rows)==KEYS and len({v.strip() for _,v in rows if v.strip()})==6,
            k+' S P N X B I')
    return '\n'.join(f'{key} {v}' for key,v in rows)


def criteria(k):
    body = validate_task(k, source(k).read_text())
    return sha(body.encode())


def make(k):
    t = TASKS[k]
    body = source(k).read_text()
    validate_task(k, body)
    title, _, content = body.partition('\n')
    before = ', '.join(t['startAfter']) or 'приёмки W1'
    after = ', '.join(t['feeds']) or 'владелец продукта'
    tags = ' · '.join(', '.join(t[name]) for name in ('contracts','journeys','backlog') if t[name])
    test = t['plannedTest']
    return f"""{title}

{actor(k,'executor')} → {actor(k,'review')} · {t['group']} · {t['slot']} · {', '.join(t['profiles'])} · {tags}

После {before}. Передать результат → {after}.
{content.rstrip()}

Из `/app` на нужном профиле выполнить этот файл и только относящиеся к задаче проверки I. Тесты W2 из I передавать по пути явно.

```sh
php -d memory_limit=512M vendor/bin/phpunit -c /repo/phpunit.xml /repo/tests/Acceptance/Wave2/{test}.php --fail-on-empty-test-suite --fail-on-skipped
```

[Карточка](../tasks/{k}.md) · [Стенд и порог blocking](../WAVE2-ORCHESTRATOR-AND-ROSTER.md) · [Handoff](../../WAVE2-EXECUTION-PROMPT.md#один-handoff-и-решения-владельца) · W1 `{BASE[:7]}`
"""


def digest(k):
    body = make(k)
    require((W/'briefs'/f'{k}.md').read_text()==body, k+' brief устарел')
    return sha(body.encode())


def prompt(k, role):
    rule = section_text(ROLES.read_text(),role).split('\n',1)[1].strip()
    content = OPS[k]['title']
    if role in ('executor','review'):
        rule += '\n\n'+section_text(ROLES.read_text(),'lean').split('\n',1)[1].strip()
        content = make(k)
    result = f'{actor(k,role)} · {k} · SHA-256 {digest(k)}\n\n{rule}\n\n{content}'
    require(len(result.encode())<=10240, k+' '+role+' >10 КиБ')
    return result


def check_links(path):
    for target in re.findall(r'\]\(([^)]+)\)',path.read_text()):
        if target.startswith(('https://','http://','mailto:')):
            continue
        rel, _, anchor = unquote(target).partition('#')
        dest = (path.parent/rel).resolve() if rel else path
        require(PLAN.parent in dest.parents and dest.is_file(), f'{path} → {target}')
        if anchor:
            data = dest.read_text()
            slugs = [re.sub(r'[^\w -]', '', s.lower()).replace(' ','-')
                     for s in re.findall(r'^#+ (.+)$',data,re.M)]
            require(f'id="{anchor}"' in data or anchor in slugs, f'{path} → #{anchor}')


def verify(render=False):
    graph(OPS)
    rows_scope = re.findall(r'^\| (W2-\d{2}) \| ([^|]+) \|', (W/'WAVE2-BASELINE.md').read_text(), re.M)
    require(len(rows_scope)==len(dict(rows_scope))==20, 'нужны решения по всем 20 направлениям')
    for group, ids in rows_scope:
        expected = [k for k,t in TASKS.items() if group in t['backlog']]
        require(ids.strip()==(', '.join(expected) if expected else 'Вне W2') and (expected or group in OUTSIDE),
                'решение и очередь расходятся '+group)
    paths = {source(k) for k in TASKS}
    require(set((W/'tasks').glob('*.md'))==paths, 'состав tasks')
    rows = ['| Задание | После | Слот | Исполнитель → рецензент | Группа | Профили | Выходной тест |',
            '|---|---|---|---|---|---|---|']
    docs = {}
    for k,t in TASKS.items():
        body = make(k)
        require(not (set(re.findall(r'\bT\d{2}\b',body))-{f'T{i:02}' for i in range(1,47)}), k+' неизвестная задача')
        require(len(body.encode())<=MAX_BYTES, k+' >8 КиБ')
        docs[W/'briefs'/f'{k}.md'] = body
        rows.append(f"| [{k}](briefs/{k}.md) · [{t['title']}](tasks/{k}.md) | "
                    f"{', '.join(t['startAfter']) or 'старт'} | {t['slot']} | "
                    f"{actor(k,'executor')} → {actor(k,'review')} | {t['group']} | {', '.join(t['profiles'])} | `{t['plannedTest']}` |")
    start,end = '<!-- roster -->','<!-- /roster -->'
    head, tail = ROSTER.read_text().split(start)
    _, tail = tail.split(end)
    docs[ROSTER] = head+start+'\n'+'\n'.join(rows)+'\n'+end+tail
    for path,body in docs.items():
        if render and (not path.exists() or path.read_text()!=body):
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text(body)
        require(path.read_text()==body, str(path)+' устарел, сверить источники и выполнить render')
    require(set((W/'briefs').glob('*.md'))==set(docs)-{ROSTER}, 'состав briefs')
    for path in [*W.rglob('*.md'),EXECUTION,ROLES]:
        check_links(path)
    for k in TASKS:
        for role in ('executor','review',*POST):
            prompt(k,role)
    sizes = [len(body.encode()) for p,body in docs.items() if p!=ROSTER]
    print(f'W2 · {len(TASKS)} заданий · {min(sizes)}…{max(sizes)} байт · DAG → {FINAL} · '
          f'{len(GROUPS)} групп · 20 решений · {len(OUTSIDE)} вне W2 · S P N X B I · роли и ссылки OK')


if __name__=='__main__':
    try:
        OPS,TASKS,OUTSIDE,GROUPS = load()
        w1.main(sys.modules[__name__])
    except (ValueError,KeyError,TypeError,OSError) as exc:
        sys.exit('STOP · '+str(exc))
else:
    OPS,TASKS,OUTSIDE,GROUPS = load()
