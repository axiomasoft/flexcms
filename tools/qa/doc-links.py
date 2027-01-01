#!/usr/bin/env python3
"""Check repository Markdown paths, heading fragments and source line references offline."""
from pathlib import Path
import re
from urllib.parse import unquote, urlsplit

ROOT = Path(__file__).resolve().parents[2]


def prose(file):
    fence = None
    for number, line in enumerate(file.read_text().splitlines(), 1):
        block = re.match(r'^\s*(`{3,}|~{3,})', line)
        if block:
            if not fence:
                fence = block[1]
            elif block[1].startswith(fence):
                fence = None
        elif not fence:
            yield number, line


def fragments(file):
    result = set()
    for _, line in prose(file):
        if line.startswith('#'):
            name = re.sub(r'[^\w -]', '', line.lstrip('#').strip().lower()).replace(' ', '-')
            result.add(name)
    return result


errors = []
links = 0
docs = [ROOT / 'AGENTS.md', *sorted((ROOT / 'docs').rglob('*.md'))]
for tree in ('core', 'packages'):
    docs.extend(sorted((ROOT / tree).rglob('AGENTS.md')))
for file in docs:
    for number, line in prose(file):
        for match in re.finditer(r'\[[^\]]*\]\(([^ )]+)\)', line):
            url = urlsplit(match[1])
            if url.scheme or url.netloc:
                continue
            links += 1
            path = (file.parent / unquote(url.path)).resolve() if url.path else file
            anchor = unquote(url.fragment)
            if not path.is_relative_to(ROOT) or not path.exists():
                reason = 'missing path'
            elif anchor and path.suffix == '.md' and anchor not in fragments(path):
                reason = 'missing heading'
            elif anchor and re.fullmatch(r'L\d+', anchor) and not 1 <= int(anchor[1:]) <= len(path.read_bytes().splitlines()):
                reason = 'line outside file'
            else:
                continue
            errors.append(f'{file.relative_to(ROOT)}:{number} {reason}: {match[1]}')
print(f'{len(docs)} documents, {links} local links, {len(errors)} errors')
if errors:
    raise SystemExit('\n'.join(errors))
