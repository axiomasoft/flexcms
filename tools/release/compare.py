"""Validate the retained set and compare two independent runs across all 4 editions."""
from hashlib import sha256
from pathlib import Path
import json
import sys


def load(root, edition):
    files = list((Path(root) / edition).glob('*/manifest.json'))
    if len(files) != 1:
        raise ValueError(f'expected one release of {edition}')
    path = files[0]
    manifest = json.loads(path.read_bytes())
    if manifest['edition'] != edition or manifest['tree'] != path.parent.name:
        raise ValueError(path)
    for name, digest in manifest['artifacts'].items():
        if sha256((path.parent / name).read_bytes()).hexdigest() != digest:
            raise ValueError(name)
    return manifest, json.loads((path.parent / 'sbom.json').read_bytes())


base = None
for edition in ('cms', 'store', 'store-enterprise', 'agency'):
    a, packages = load(sys.argv[1], edition)
    b, _ = load(sys.argv[2], edition)
    if a != b:
        raise ValueError(f'{edition} artifact drift')
    if base is None:
        base = packages
    for name in base:
        if base[name] != packages[name]:
            raise ValueError(f'{name} drift')
    print(edition, a['files'], a['tree'], a['artifacts']['application.zip'], len(packages),
          sorted(packages.keys() - base.keys()))
