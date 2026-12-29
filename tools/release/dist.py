"""Recreate the local Composer dist repository 100% offline from embedded extra/ packages."""
import hashlib
import io
import json
from pathlib import Path
import sys
import zipfile

out = Path(sys.argv[2] if len(sys.argv) >= 3 else sys.argv[1])
out.mkdir(parents=True, exist_ok=True)
manifest = json.loads(Path('extra/manifest.json').read_text(encoding='utf-8'))

packages = {}
facts = {}


def publish(path: Path, data: bytes) -> None:
    if path.exists():
        if path.read_bytes() != data:
            raise ValueError(f'Immutable artifact drift: {path}')
    else:
        with path.open('xb') as f:
            f.write(data)


def pack_dir(pkg_dir: Path, canonical_name: str, version: str, origin_url: str, origin_commit: str, rel_path: str) -> None:
    if canonical_name in facts:
        raise ValueError(f'Duplicate package: {canonical_name}')
    if canonical_name.startswith(('axiomasoft/', 'axioma-studio/')):
        raise ValueError(f'Forbidden vendor prefix: {canonical_name}')
    cj = json.loads((pkg_dir / 'composer.json').read_text(encoding='utf-8'))
    if cj.get('name') != canonical_name or cj.get('license') != 'MIT':
        raise ValueError(f'Invalid manifest for {canonical_name}: name={cj.get("name")}, license={cj.get("license")}')

    files = {}
    for f in sorted(pkg_dir.rglob('*')):
        if f.is_symlink():
            raise ValueError(f'Refusing symlink in {f}')
        if not f.is_file():
            continue
        rel = str(f.relative_to(pkg_dir)).replace('\\', '/')
        files[rel] = f.read_bytes()

    stream = io.BytesIO()
    with zipfile.ZipFile(stream, 'w') as z:
        for rel_file, content in sorted(files.items()):
            entry = zipfile.ZipInfo('package/' + rel_file)
            entry.external_attr = (0o100755 if rel_file.startswith('bin/') else 0o100644) << 16
            z.writestr(entry, content)
    data = stream.getvalue()
    digest = hashlib.sha256(data).hexdigest()
    publish(out / f'{digest}.zip', data)
    shasum = hashlib.sha1(data).hexdigest()
    dist = dict(type='zip', url=f'file:///dist/{digest}.zip', reference=origin_commit, shasum=shasum)
    packages[canonical_name] = {version: dict(cj, version=version, dist=dist)}
    facts[canonical_name] = dict(
        url=origin_url,
        path=rel_path,
        commit=origin_commit,
        version=version,
        sha256=digest,
        sha1=shasum,
        license=cj['license'],
        requires=cj.get('require', {}),
        bytes=len(data),
    )


# 1. CoreX packages
corex = manifest['corex']
for dir_name, name in sorted(corex['packages'].items()):
    pack_dir(
        Path('extra/corex/packages') / dir_name,
        name,
        corex['version'],
        corex['url'],
        corex['commit'],
        f'extra/corex/packages/{dir_name}',
    )

# 2. CoreX vendored upstream packages (packman, azguard, chatom, vaulter base, tenant PHP)
corex_vendor_manifest = json.loads(Path('extra/corex/extra/vendors/manifest.json').read_text(encoding='utf-8'))
for vrepo, vspec in sorted(corex['vendors'].items()):
    vurl = corex_vendor_manifest['vendors'][vrepo]['url']
    for dir_name, name in sorted(vspec['packages'].items()):
        sub = f"{vspec['subdir']}/{dir_name}"
        pack_dir(
            Path('extra/corex/extra/vendors') / vrepo / sub,
            name,
            vspec['version'],
            vurl,
            vspec['commit'],
            f'extra/corex/extra/vendors/{vrepo}/{sub}',
        )

# 3. Commerz packages
cmz = manifest['vendors']['commerz']
for dir_name, name in sorted(cmz['packages'].items()):
    sub = f"{cmz['subdir']}/{dir_name}"
    pack_dir(
        Path('extra/vendors/commerz') / sub,
        name,
        cmz['version'],
        cmz['url'],
        cmz['commit'],
        f'extra/vendors/commerz/{sub}',
    )

for filename, body in [('origins.json', facts), ('packages.json', dict(packages=packages))]:
    publish(out / filename, (json.dumps(body, indent=2, sort_keys=True) + '\n').encode('utf-8'))
print(f'Built offline dist: {len(packages)} packages -> {out}')
