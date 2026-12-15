"""Validate the retained set and compare two independent runs."""
from hashlib import sha256
from pathlib import Path
import json
import sys


def load(root, profile):
    files = list((Path(root)/profile).glob('*/manifest.json'))
    if len(files) != 1:
        raise ValueError(f'expected one release of {profile}')
    path = files[0]
    manifest = json.loads(path.read_bytes())
    if manifest['profile'] != profile or manifest['tree'] != path.parent.name:
        raise ValueError(path)
    for name, digest in manifest['artifacts'].items():
        if sha256((path.parent / name).read_bytes()).hexdigest() != digest:
            raise ValueError(name)
    return manifest, json.loads((path.parent/'sbom.json').read_bytes())


for profile in ('cms', 'store', 'studio'):
    a, packages = load(sys.argv[1], profile)
    b, _ = load(sys.argv[2], profile)
    if a != b:
        raise ValueError(f'{profile} artifact drift')
    if profile == 'cms':
        base = packages
    for name in base:
        if base[name] != packages[name]:
            raise ValueError(f'{name} drift')
    print(profile, a['files'], a['tree'], a['artifacts']['application.zip'], len(packages),
          sorted(packages.keys() - base.keys()))
