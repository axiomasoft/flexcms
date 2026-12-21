"""Проверяет неизменность и подписи публичных тестовых векторов, без запуска установщика."""
from base64 import b64decode
from hashlib import sha256
import json
from pathlib import Path

from cryptography.exceptions import InvalidSignature
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PublicKey

DIR = Path(__file__).resolve().parent


def read(name):
    return json.loads((DIR/name).read_bytes())


def check(key, signed, data, fmt):
    if key['kid'] != signed['kid']:
        raise ValueError('kid')
    pub = Ed25519PublicKey.from_public_bytes(b64decode(key['publicKeyB64'], validate=True))
    signature = b64decode(signed['signatureB64'], validate=True)
    message = b'flexcms/'+fmt.encode('ascii')+b'\0'+data
    pub.verify(signature, message)
    try:
        pub.verify(signature, message[:-1]+bytes([message[-1]^1]))
    except InvalidSignature:
        return
    raise ValueError('Изменённый образец принят')


def main():
    hashes = (DIR/'SHA256SUMS').read_text(encoding='ascii').splitlines()
    expected = {p.relative_to(DIR) for p in DIR.rglob('*.json')}
    seen = set()
    for line in hashes:
        value, name = line.split('  ', 1)
        path = Path(name)
        if path not in expected or sha256((DIR/path).read_bytes()).hexdigest()!=value:
            raise ValueError(path)
        seen.add(path)
    if seen!=expected or len(seen)!=len(hashes):
        raise ValueError('Перечень JSON')
    root = read('rotation.json')
    before, after = root['initialTrust'], root['candidate']
    data = b64decode(root['payloadB64'], validate=True)
    if json.loads(data)!=after or before['version']!=after['previous'] or before['version']+1!=after['version']:
        raise ValueError('Версия корня')
    if sha256((DIR/'trust-test.json').read_bytes()).hexdigest()!=after['trustSetDigest']:
        raise ValueError('Дайджест набора ключей')
    for key, signature in zip((before, after),root['signatures'],strict=True):
        check(key,signature,data,'trust-root.v1')
    keys = {k['kid']:k for k in read('trust-test.json')['keys']}
    paths = sorted((DIR/'signed').glob('*.json'))
    for path in paths:
        envelope = read(path)
        key = keys[envelope['kid']]
        payload = b64decode(envelope['payloadB64'],validate=True)
        record = json.loads(payload)
        if record['kid']!=key['kid'] or record['format']!=key['format'] or envelope['format']!=key['format']:
            raise ValueError(path)
        if key['issuer'] != record.get('issuer', record.get('publisher')):
            raise ValueError(path)
        check(key,envelope,payload,key['format'])
    print('Суммы',len(hashes),'подписи',len(paths)+2,'отказ после изменения байта',len(paths)+2)


if __name__ == '__main__':
    main()
