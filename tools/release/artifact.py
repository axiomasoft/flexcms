"""Package an inspected --no-dev root. Run in the source checkout."""
import hashlib
import json
from pathlib import Path
import sys
import zipfile


def digest(data):
    return hashlib.sha256(data).hexdigest()


def read(path):
    return json.loads(Path(path).read_bytes())


def save(path, data):
    with path.open('x') as stream:
        json.dump(data, stream, sort_keys=True, indent=2)
        stream.write('\n')


root, theme, output = map(Path, sys.argv[1:])
plan = read(root / 'bootstrap/plan.json')
profile = plan['profile']
lock = root / 'composer.lock'
if plan['lock'] != digest(lock.read_bytes()) or read(root / 'vendor/composer/installed.json')['dev']:
    raise ValueError('production lock required')
schema_map = root / 'config/platform/schema-map.json'
if not plan.get('schemaMap') or not schema_map.is_file() or plan['schemaMap'] != digest(schema_map.read_bytes()):
    raise ValueError('schema map provenance')
assets = read('config/platform/theme.json')
css = (theme / assets['entry']).read_bytes()
if digest(css) != assets['sha256'] or digest((theme / 'pnpm-lock.yaml').read_bytes()) != assets['lock']:
    raise ValueError('theme provenance')
css += ('\n:root{--accent:' + assets['variants'][profile] + '}\n').encode()
entry = 'theme-' + digest(css) + '.css'
(root / 'public' / entry).write_bytes(css)
(root / 'public/LICENSE.themeply').write_bytes((theme / 'LICENSE').read_bytes())
files = {}
inventory = {k: [] for k in ('migrations', 'Models', 'Jobs', 'Events')}
paths = ['config','bootstrap','vendor','public','packages','config/platform','artisan','composer.json','composer.lock']
current = bool(plan.get('release'))
if current:
    paths.extend(['bootstrapper/src', 'app/Providers/PublicationBindings.php', 'app/Publication',
                  'themes/agency', 'themes/showcase', 'database/migrations', 'pnpm-lock.yaml'])
for name in paths:
    path = root / name
    if path.is_symlink() or not path.exists():
        raise ValueError(path)
    for f in (sorted(path.rglob('*')) if path.is_dir() else [path]):
        if f.is_symlink():
            raise ValueError(f)
        if not f.is_file():
            continue
        key = str(f.relative_to(root))
        if current and key.startswith('bootstrap/cache/') and key not in (
                'bootstrap/cache/modules.php', 'bootstrap/cache/flex-blocks.php'):
            continue
        if profile != 'store' and key.startswith(('vendor/commerz/core', 'packages/storefront/', 'bootstrap/Storefront')):
            raise ValueError(key)
        files[key] = {'sha256': digest(f.read_bytes()), 'bytes': f.stat().st_size}
        for kind in inventory:
            if kind in f.parts and f.suffix == '.php':
                inventory[kind].append(key)
tree = digest(json.dumps(files, sort_keys=True).encode())
out = output / profile / tree
out.mkdir(parents=True, exist_ok=False)
origins = read('config/platform/origins.json')
graph, sbom, exceptions = {}, {}, {}
for p in read(lock)['packages']:
    name = p['name']
    graph[name] = p.get('require', {})
    license_ids = p.get('license', [])
    if not license_ids:
        raise ValueError('missing license ' + name)
    if license_ids != ['MIT']:
        exceptions[name] = license_ids
    sbom[name] = dict(version=p['version'], licenses=license_ids,
                      origin=origins.get(name, p.get('source')), dist=p['dist'],
                      installedBytes=sum(v['bytes'] for k, v in files.items() if k.startswith('vendor/'+name+'/')))
save(out/'sbom.json', sbom)
save(out/'license-exceptions.json', exceptions)
save(out/'graph.json', graph)
save(out/'tree.json', files)
save(out/'inventory.json', inventory)
save(out/'assets.json', dict(assets, entry=entry, sha256=digest(css), sourceSha256=assets['sha256'],
                             commit=read('config/platform/workspace.json')['themeon']['commit'], javascript=[]))
for key in ['composer.json','composer.lock','bootstrap/plan.json','reports/cold.json','reports/warm.json']:
    (out/Path(key).name).write_bytes((root/key).read_bytes())
archive = out/'application.zip'
with zipfile.ZipFile(archive, 'x') as z:
    for key in sorted(files):
        data = (root/key).read_bytes()
        if digest(data) != files[key]['sha256']:
            raise ValueError(key)
        info = zipfile.ZipInfo(key)
        info.external_attr = (0o100755 if (key == 'artisan' or key.startswith('vendor/bin/')) else 0o100644) << 16
        z.writestr(info, data, compress_type=zipfile.ZIP_DEFLATED)
save(out/('artifact.json' if current else 'manifest.json'), dict(profile=profile, tree=tree, lock=plan['lock'],
     files=len(files), artifacts={p.name:digest(p.read_bytes()) for p in out.iterdir()}))
print(profile, tree, len(files), len(sbom))
