"""Recreate the private Composer repository from git objects, never checkout files."""
import hashlib
import io
import json
from pathlib import Path
import subprocess
import sys
import tarfile
import zipfile

src, out = map(Path, sys.argv[1:3])
out.mkdir(parents=True, exist_ok=True)
workspace = json.loads(Path('profiles/workspace.json').read_text())
packages = {}
facts = {}


def git(*args):
    return subprocess.check_output(['git', '-C', src / repo, *args])


def publish(path, data):
    if path.exists():
        if path.read_bytes() != data:
            raise ValueError(f'Immutable: {path}')
    else:
        with path.open('xb') as f:
            f.write(data)


for repo, unit in workspace.items():
    ref = unit['commit']
    url = unit['url']
    if not (src / repo).exists():
        subprocess.run(['git', 'init', '-q', src / repo], check=True)
        git('remote', 'add', 'origin', url)
    if git('remote', 'get-url', 'origin').decode().strip() != url:
        raise ValueError(repo)
    if subprocess.run(['git', '-C', src / repo, 'rev-parse', '--verify', '--quiet',
                       ref + '^{commit}'], stdout=subprocess.DEVNULL).returncode:
        git('fetch', '--depth=1', 'origin', ref)
    if git('rev-parse', ref + '^{commit}').decode().strip() != ref:
        raise ValueError(ref)
    if unit['ecosystem'] == 'pnpm':
        continue
    pins = unit.get('packagePins', {})
    for part, name in unit['packages'].items():
        pkg_ref = pins.get(name, {}).get('commit', ref)
        pkg_version = pins.get(name, {}).get('version', unit['version'])
        if subprocess.run(['git', '-C', src / repo, 'rev-parse', '--verify', '--quiet',
                           pkg_ref + '^{commit}'], stdout=subprocess.DEVNULL).returncode:
            git('fetch', '--depth=1', 'origin', pkg_ref)
        path = 'packages/' + part
        archive = git('archive', '--format=tar', pkg_ref + ':' + path)
        with tarfile.open(fileobj=io.BytesIO(archive)) as tar:
            files = {f.name: tar.extractfile(f).read() for f in tar if f.isfile()}
        files.setdefault('LICENSE', git('show', pkg_ref + ':LICENSE'))
        manifest = json.loads(files['composer.json'])
        if name != manifest['name'] or name in facts or manifest['license'] != 'MIT':
            raise ValueError(name)
        version = pkg_version
        stream = io.BytesIO()
        with zipfile.ZipFile(stream, 'w') as z:
            for file, content in sorted(files.items()):
                entry = zipfile.ZipInfo('package/' + file)
                entry.external_attr = 0o100644 << 16
                z.writestr(entry, content)
        data = stream.getvalue()
        digest = hashlib.sha256(data).hexdigest()
        publish(out / (digest + '.zip'), data)
        dist = dict(type='zip', url=f'file:///dist/{digest}.zip', reference=pkg_ref,
                    shasum=hashlib.sha1(data).hexdigest())
        packages[name] = {version: dict(manifest, version=version, dist=dist)}
        facts[name] = dict(url=url, path=path, commit=pkg_ref, version=version,
                           tree=git('rev-parse', pkg_ref + ':' + path).decode().strip(),
                           sha256=digest, sha1=dist['shasum'], license=manifest['license'],
                           requires=manifest['require'], bytes=len(data))
for filename, body in [('origins.json', facts), ('packages.json', dict(packages=packages))]:
    publish(out / filename, (json.dumps(body, indent=2, sort_keys=True) + '\n').encode())
