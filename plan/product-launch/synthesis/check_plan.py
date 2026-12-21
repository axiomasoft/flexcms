"""Статическая сверка документов и данных W1 без загрузки продукта и сети."""
from collections import Counter
import graphlib
import hashlib
import json
from pathlib import Path
import re
import sys
from urllib.parse import unquote

PLAN = Path(__file__).resolve().parents[2]
BASE = PLAN / 'product-launch'
WAVE = BASE / 'wave1'


def verify(condition, detail):
    if not condition:
        raise ValueError(detail)


def contents(path):
    return path.read_text(encoding="utf-8")


def payload(path):
    return json.loads(contents(path))


def digest(value):
    canonical = json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(',', ':'))
    return hashlib.sha256(canonical.encode()).hexdigest()


def ids(text, letter):
    matches = set(re.findall(r'\b' + letter + r'[0-9]+\b', text))
    for lo, hi in re.findall(letter + r'(\d+)[–-]' + letter + r'(\d+)', text):
        matches.update(letter + str(n) for n in range(int(lo), int(hi)+1))
    return matches


def table(path, prefix):
    return {match[1]:line.split('|')[1:-1] for line in contents(path).splitlines()
            if (match := re.match(r'^\| \[?(' + prefix + r'\d+)\b', line))}


def graph(records, edge, last):
    dependencies = {key:set(row[edge]) for key, row in records.items()}
    for key, parents in dependencies.items():
        verify(parents <= records.keys(), (key, parents))
    sequence = list(graphlib.TopologicalSorter(dependencies).static_order())
    ancestors = {}
    for key in sequence:
        ancestors[key] = {key}.union(*(ancestors[parent] for parent in dependencies[key]))
    verify(ancestors[last] == records.keys(), "Есть необязательная ветка " + last)
    print(last[0], len(sequence), "зависимостей", sum(map(len, dependencies.values())))
    return ancestors


def check_documents():
    counts = Counter()
    for path in sorted(PLAN.rglob('*')):
        if path.suffix=='.json':
            payload(path)
            counts['JSON'] += 1
        if path.suffix != '.md' or 'converted' in path.parts:
            continue
        counts['MD'] += 1
        body = contents(path)
        verify(len(re.findall('^```',body,re.M)) % 2 == 0, path)
        for block in re.findall(r'^```json\s*\n(.*?)^```',body,re.M|re.S):
            json.loads(block)
            counts['JSON в Markdown'] += 1
        text = re.sub(r'^```[^\n]*\n.*?^```[ \t]*$', '', body, flags=re.M|re.S)
        width = None
        for number, line in enumerate(text.splitlines(),1):
            if not line.startswith('|'):
                width = None
                continue
            n = len(re.findall(r'(?<!\\)\|',line))
            if width is None:
                counts['таблицы'] += 1
                width = n
            verify(width==n and line.endswith('|'), (path, number, width, n))
        for url in re.findall(r'\[[^\]\n]+\]\(([^)\n]+)\)',text):
            if url.startswith(('http:', 'https:', 'mailto:')):
                continue
            base, _, anchor = unquote(url).partition('#')
            dest = path.parent / base if base else path
            verify(dest.is_file(), (path, url))
            if anchor:
                verify('id="'+anchor+'"' in contents(dest), (path, url, 'anchor'))
            counts['локальные ссылки'] += 1
    print(dict(counts))


def check_design():
    manifest = payload(BASE/'seams.v1.json')
    verify([r['id'] for r in manifest['waves']]==['W1','W2'], 'waves')
    def index(part, size):
        rows = manifest[part]
        lookup = {row['id']:row for row in rows}
        verify(len(lookup)==len(rows)==size, part)
        for row in rows:
            verify((PLAN/row['file']).is_file(),row['file'])
        return lookup
    m = index('milestones',6)
    t = index('tasks',19)
    c = index('contracts',10)
    j = index('journeys',8)
    d = index('decisions',52)
    closure = graph(m,'acceptAfter','M6')
    graph(t,'startAfter','T19')
    index_text = contents(WAVE/'INDEX.md')
    arrows = set(re.findall(r'(M\d) --> (M\d)', index_text))
    verify(arrows=={(dep,k) for k,r in m.items() for dep in r['acceptAfter']}, 'diagram')
    task_table = table(WAVE/'tasks.md','T')
    for key,row in t.items():
        file = contents(PLAN/row['file'])
        verify(all(item in file for item in ('Цель и владелец','Граница и блокеры','Результат',
            'Успех','Отказ','Возврат и доказательство','Что проверить по исследованиям','Передача в проверку')), key)
        verify((PLAN/row['classes']).is_file() and row['plannedTest'] in file, key)
        verify(set(row['startAfter'])==ids(task_table[key][1],'T'),key+' startAfter')
        verify(set(row['contracts'])==ids(task_table[key][3],'C'),key+' contracts')
        verify(set(row['feeds'])=={n for n,s in t.items() if key in s['startAfter']},key+' feeds')
        verify(key in m[row['milestone']]['tasks'],key+' milestone')
        for dep in row['startAfter']:
            verify(t[dep]['milestone'] in closure[row['milestone']],key+' cycle')
        for prop, group in [('contracts',c),('journeys',j),('decisions',d)]:
            verify(set(row[prop]) == {k for k,r in group.items() if key in r['tasks']}, (key,prop))
            for item in row[prop]:
                verify('/'+item+'.md)' in file,(key,item))
        for item in row['neon']:
            verify('/'+item+'.md)' in file,(key,item))
    for prop,prefix,count in [('neon','N',15),('experiments','P',6)]:
        expected = {prefix+str(i).zfill(2 if prefix=='N' else 1) for i in range(1,count+1)}
        verify({a for row in t.values() for a in row[prop]}==expected,prop)
    for k,row in c.items():
        verify(row['owner'] and row['tasks'] and row['journeys'],k)
        verify(set(row['journeys'])=={a for a,r in j.items() if k in r['contracts']},k)
        verify(set(row['journeys'])==ids(table(WAVE/'specs/README.md','C')[k][-1],'J'),k)
    for k,row in j.items():
        verify(set(row['contracts'])==ids(table(WAVE/'INDEX.md','J')[k][-1],'C'),k)
    prompts = list((BASE/'deep-research').glob('[0-9][0-9]-*.md'))
    verify(len(prompts)==len(list((BASE/'synthesis/converted').glob('[0-9][0-9].md')))==26,'prompts')
    questions = {k:q.strip() for f in prompts for k,q in re.findall(r'\*\*(D\d\d[AB])\.\*\* (.*)',contents(f))}
    verify(set(questions)==set(d),'decisions')
    review = contents(BASE/'synthesis/review.md')
    w2 = table(BASE/'wave2/WAVE2-BACKLOG.md','W2-')
    verify(len(w2)==20,'W2')
    for key,row in d.items():
        source = contents(PLAN/row['source'])
        lines = [line for line in source.splitlines() if line.startswith('| **'+key+'** ')]
        verify(len(lines)==1 and questions[key] in lines[0] and key[1:3]+'.md)' in lines[0],key)
        verify(len(lines[0].split('|'))==10 and row['tasks'] and '['+key+']' in review,key)
        refs = set(re.findall(r'W2-\d\d',lines[0].split('|')[-2]))
        verify(refs and refs <= w2.keys(),key)
    storage = manifest['storage']
    writers = {row['name']:row['writer'] for row in storage if row['readers'] and row['writer']}
    verify(len(writers)==len(storage),'writer/reader')
    sql = [key for path in (PLAN/'examples/migrations').glob('*.sql.example')
           for key in re.findall(r'(?im)^CREATE TABLE ([a-z_]+)',contents(path))]
    verify(len(sql)==len(set(sql))==23 and set(sql)<=writers.keys(),sql)
    for row in storage:
        verify(row['name'] in contents(WAVE/'specs/ownership.md'),row['name'])
    print('Промпты',len(prompts),'D',len(d),'C ↔ J',sum(len(r['journeys']) for r in c.values()),
          'владельцы таблиц',len(writers),'новые таблицы',len(sql))


def check_values():
    def fixture(key):
        return payload(PLAN/'examples/golden-vectors'/(key+'.json'))
    quote = fixture('J6/quote')
    terms = fixture('J6/terms')
    confirm = fixture('J6/confirm')
    order = fixture('J6/placement')
    verify(terms == quote['terms'] and digest(terms) == quote['termsHash']==confirm['termsHash'],'terms')
    verify(terms['totals']==fixture('J6/changed-address')['totals']
           and digest(fixture('J6/changed-address'))!=digest(terms),'pickup')
    verify(quote['issuedAt']<=order['acceptedAt']<quote['expiresAt'],'accept time')
    verify(quote['offerId']==confirm['offerId']==order['offerId'],'offer')
    for gen,rev,limit in [('g41','r8',4),('g43','r9',8)]:
        page = fixture('J5/page-'+gen)
        verify(page['generation']==gen and page['revision']==rev and page['blocks'][1]['data']['limit']==limit,gen)
        verify(page['entities']['offer:v1']==fixture('J5/offers')['items'][0],gen)
    verify(quote['total']==order['total']==fixture('J5/offers')['items'][0]['price']==confirm['expectedTotal'],'money')
    verify(fixture('J1/entitlement')['addons'][0]['packageId']==fixture('J7/package')['packageId'],'package')
    verify(fixture('J6/event')['orderId']==order['orderId'],'effect')
    verify(digest(fixture('J8/intent-57'))==fixture('J8/confirmed-58')['previousDigest'],'intent')
    verify(digest(fixture('J8/confirmed-58'))==fixture('J8/checkpoint')['digest'],'checkpoint')
    print('Связи J1–J8 в контрольных данных подтверждены')


if __name__ == '__main__':
    check_documents()
    check_design()
    check_values()
    sys.path.insert(0,str(PLAN/'supervisor-kit'))
    from packets import verify as check_packets
    check_packets()
