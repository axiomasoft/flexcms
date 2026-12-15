"""Короткие задания W1. Текст критериев берётся из действующих T и карты связей."""
from hashlib import sha256
import json
from pathlib import Path
import re

PLAN = Path(__file__).resolve().parents[1]
P = PLAN / 'product-launch'
W = P / 'wave1'
TASKS = {t['id']:t for t in json.loads((P/'seams.v1.json').read_text())['tasks']}
OPS = json.loads((W/'operations.v1.json').read_text())['tasks']
ROSTER = W / 'WAVE1-ORCHESTRATOR-AND-ROSTER.md'
KEYS = ('S','P','N','X','B','I')
MAX_BYTES = 8192
FAMILIES = {'Hydrogen':'Astra', 'Astra':'Neon', 'Neon':'Astra'}


def require(ok, msg):
    if not ok:
        raise ValueError(msg)


def sha(data):
    return sha256(data).hexdigest()


def section_text(text, title):
    """Включить подзаголовки, остановиться перед соседним разделом того же уровня."""
    header = re.search(r'^(#{2,3}) '+re.escape(title)+r'$',text,re.M)
    require(header is not None, title)
    end = re.search(r'^#{1,'+str(len(header[1]))+r'} ',text[header.end():],re.M)
    return text[header.start():header.end()+end.start() if end else None].strip()


def experiment_text(text, ident):
    block=text.split('<a id="'+ident.lower()+'"></a>')
    require(len(block)==2, ident)
    return block[1].split('<a id="')[0].strip()


def sources(key):
    t, o = TASKS[key], OPS[key]
    yield PLAN/t['file']
    for group, directory in [('contracts','specs'), ('journeys','examples'), ('neon','materials')]:
        for ident in t[group]:
            yield W/directory/(ident+'.md')


def fingerprint(key):
    # Изменение связанного требования требует повторной сверки только затронутых T.
    o=OPS[key]
    excerpt=section_text((PLAN/o['read']).read_text(),o['section'])
    probes=[experiment_text((W/'experiments.md').read_text(),x) for x in TASKS[key]['experiments']]
    data = [TASKS[key],o,excerpt,probes,[(str(p.relative_to(PLAN)),sha(p.read_bytes())) for p in sources(key)]]
    return sha(json.dumps(data, sort_keys=True).encode())


def links(keys, folder):
    return ' · '.join(f'[{x}](../{folder}/{x}.md)' for x in keys)


def make(key):
    t, o = TASKS[key], OPS[key]
    body = (PLAN/t['file']).read_text()
    def field(name):
        found = re.findall(r'^- \*\*'+name+r'\.\*\* (.+)$', body, re.M)
        require(len(found)==1, key+' '+name)
        return re.sub(r'\[([^\]]+)\]\([^)]+\)', r'\1', found[0])
    section = '## '+o['section']
    require(any(x in (section,'#'+section) for x in (PLAN/o['read']).read_text().splitlines()),key+' section')
    require(2 <= len(o['increments']) <= 3 and o['challenge'],key+' increments')
    require(FAMILIES[o['executor']]==o['reviewer'] and o['reviewer']!='Hydrogen',key+' reviewer')
    require(o['slot'] in {'build','light','pg','recovery'}, key+' slot')
    before = ', '.join(t['startAfter']) or 'исходный SHA, разрешённые источники и чистое окружение P1'
    after = ', '.join(t['feeds']) or 'владелец продукта'
    needles = links(t['contracts'],'specs')+' · '+links(t['journeys'],'examples')
    extra = [f'[{x}](../experiments.md#{x.lower()})' for x in t['experiments']]
    if t['neon']:
        extra.append(links(t['neon'],'materials'))
    cuts = '\n'.join(f'{i}. {item}' for i,item in enumerate(o['increments'],1))
    first = re.search('^## (.+)$',body,re.M)[1]
    result = f"""# {key} · {t['title']}

{t['milestone']} · {o['executor']} High → {o['reviewer']} High · {o['slot']} · запланировано

**Вход** — {before}. **Передать** — {after}.
**Область** — {t['location']} · {t['writeSet']}. Роль — {t['role']}.

{field('Цель и владелец')} {field('Результат')}

## Порядок работы в одной карточке

{cuts}

## Общие условия исполнителя и рецензента

- **S · Границы.** {field('Граница и блокеры')}
- **P · Успех.** {field('Успех')}
- **N · Отказ.** {field('Отказ')}
- **X · Контроль.** {o['challenge']}
- **B · Возврат.** {field('Возврат и доказательство')}
- **I · Связи.** Проверить владельца записи и прямых потребителей на том же составе. Для будущего потребителя передать проверяемый пример с версией. До его запуска отметить проверку отложенной. На T19 отложенных проверок быть не должно.

Целевая проверка хоста — `vendor/bin/phpunit --filter {t['plannedTest']}`. Подтвердить реальную команду, профиль и ненулевое число исполненных проб. Для каждого ID приложить шаг, ожидаемое, наблюдение и ссылку на результат. Одного кода выхода недостаточно.

## Открывать по месту

[Шаги](../tasks/{key}.md) → «{first}». [Методы](../../../{o['read']}) → «{o['section']}».
{needles} · {' · '.join(extra)}

Входная версия `{fingerprint(key)}`. Код и тесты предложены. Уточнить расхождение с закреплённой базой до правок. [Порядок передачи](../WAVE1-ORCHESTRATOR-AND-ROSTER.md).
"""
    return '\n'.join(x.rstrip() for x in result.splitlines())+'\n'


def documents():
    require(set(TASKS)==set(OPS)=={f'T{i:02}' for i in range(1,20)}, 'T01–T19')
    require({o['executor'] for o in OPS.values()}==set(FAMILIES),'families')
    rows = ['| Задание | Исполнитель | Ревью | Ресурс | После | Выходной тест |',
            '|---|---|---|---|---|---|']
    for key,t in TASKS.items():
        o = OPS[key]
        body = make(key)
        require(len(body.encode())<=MAX_BYTES, key+' context')
        yield W/'briefs'/(key+'.md'), body
        after = ', '.join(t['startAfter']) or 'старт'
        rows.append(f"| [{key}](briefs/{key}.md) · {t['title']} | {o['executor']} | {o['reviewer']} | {o['slot']} | {after} | `{t['plannedTest']}` |")
    start, end = '<!-- roster -->', '<!-- /roster -->'
    a,b = ROSTER.read_text().split(start)
    _,c = b.split(end)
    yield ROSTER, a+start+'\n'+'\n'.join(rows)+'\n'+end+c


def verify(render=False):
    docs = list(documents())
    for path, body in docs:
        if render:
            path.parent.mkdir(parents=True,exist_ok=True)
            path.write_text(body)
        require(path.read_text()==body, str(path)+' устарел, сверить входы и выполнить render')
    require(set((W/'briefs').glob('T*.md'))=={p for p,_ in docs[:-1]},'unexpected brief')
    sizes = [len(body.encode()) for _,body in docs[:-1]]
    print(f'{len(sizes)} заданий, {min(sizes)}…{max(sizes)} байт, {len(KEYS)} условий у обеих сторон')


def digest(key):
    data = make(key)
    require((W/'briefs'/(key+'.md')).read_text()==data, key+' brief stale')
    return sha(data.encode())


def criteria(key):
    return sha(make(key).split('## Общие условия')[1].split('## Открывать')[0].encode())


def prompt(key, role):
    instructions=(PLAN/'supervisor-kit'/'roles.md').read_text()
    text=instructions.split('## '+role+'\n')[1].split('\n## ')[0].strip()
    actor={'scout':'Hydrogen Low','diagnose':'Neon High','retro':'Neon Medium',
           'executor':OPS[key]['executor']+' High','review':OPS[key]['reviewer']+' High'}[role]
    brief=digest(key)
    if role in ('executor','review'):
        data=make(key)
    else:
        data=f"{TASKS[key]['title']} · {OPS[key]['read']} → {OPS[key]['section']}"
    result=f'{actor} · {key} · SHA-256 {brief}\n\n{text}\n\n{data}'
    require(len(result.encode())<=10240, key+' role context')
    return result

