"""Measure the assembled guest path against a private nginx socket, never a remote URL."""
import argparse
import concurrent.futures
import gzip
import hashlib
import http.client
import json
import math
import os
from pathlib import Path
import platform
import re
import signal
import socket
import statistics
import subprocess as sp
import tempfile
import time


def request(sock, etag=None, cold=False, postgres_sha=None, page=1):
    connection = http.client.HTTPConnection('main.example.test', timeout=10)
    connection.sock = socket.socket(socket.AF_UNIX)
    connection.sock.settimeout(10)
    start = time.perf_counter()
    connection.sock.connect(str(sock))
    headers = {'X-Probe-Cold': '1'} if cold else ({'If-None-Match': etag} if etag else {})
    if postgres_sha:
        headers['X-Probe-Postgres'] = postgres_sha
    connection.request('GET', '/welcome' if page == 1 else f'/guide-{page}', headers=headers)
    response = connection.getresponse()
    ttfb = time.perf_counter() - start
    body = response.read()
    duration = time.perf_counter() - start
    connection.close()
    if postgres_sha:
        if response.status != 200:
            raise ValueError(('PostgreSQL probe failed', response.status, body[:200]))
        report = json.loads(body)
        if report['correct'] is not True or report['sha'] != postgres_sha:
            raise ValueError('Invalid PostgreSQL report')
        return report
    heading = 'Добро пожаловать в FlexCMS' if page == 1 else f'Путеводитель {page}'
    if response.status != (304 if etag else 200) or (not etag and heading.encode() not in body):
        raise ValueError((response.status, body[:200]))
    if re.search(rb'<script(?![^>]*type=["\x27]application/(?:ld\+)?json["\x27])', body, re.I):
        raise ValueError('Executable JS on static page')
    data = json.loads(response.getheader('X-Probe'))
    if etag and body or not response.getheader('ETag'):
        raise ValueError('Invalid conditional response')
    return dict(data, ttfb_ms=ttfb*1000, total_ms=duration*1000, etag=response.getheader('ETag'),
                html_bytes=len(body), gzip_bytes=len(gzip.compress(body)), digest=hashlib.sha256(body).hexdigest())


def measure(path, samples, concurrency):
    first = request(path)
    result = {'after_worker': first}
    for name in ['hot', 'concurrent', 'conditional', 'misses']:
        workers = concurrency if name in ('concurrent', 'misses') else 1
        etag = first['etag'] if name == 'conditional' else None
        with concurrent.futures.ThreadPoolExecutor(workers) as executor:
            start = time.perf_counter()
            runs = list(executor.map(lambda _: request(path, etag, name == 'misses'), range(samples)))
            elapsed = time.perf_counter() - start
        if any((not etag and r['digest'] != first['digest']) or r['etag'] != first['etag'] for r in runs):
            raise ValueError('Inconsistent representation')
        summary = {'rps': samples/elapsed, 'concurrency': workers, 'pids': sorted(set(r['pid'] for r in runs)),
                   'sql': sorted(set(tuple(r['tables']) for r in runs))}
        for metric in ['ttfb_ms', 'total_ms', 'boot_ms', 'sql_ms', 'cpu_ms', 'worker_max_rss_kib', 'peak_bytes', 'files', 'classes']:
            values = sorted(r[metric] for r in runs)
            summary[metric] = {f'p{q}': values[math.ceil(q*samples/100)-1] for q in (50, 95, 99)}
            summary[metric]['stddev'] = statistics.pstdev(values)
        result[name] = summary
    if len(result['concurrent']['pids']) < 2 and concurrency > 1:
        raise ValueError('Cross-worker read was not observed')
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--pages', type=int, default=1, help='Create, seal and publish 1..100 pages together')
    parser.add_argument('--samples', type=int, default=30)
    parser.add_argument('--concurrency', type=int, default=4)
    parser.add_argument('--observe', action='store_true', help='Report SQL even for pre-budget revisions')
    parser.add_argument('--browser', action='store_true', help='Measure five Chromium navigations through the private socket')
    parser.add_argument('--postgres', action='store_true', help='Explain the two warm reads in a separate GET after sampling')
    args = parser.parse_args()
    if not 1 <= args.pages <= 100:
        parser.error('pages 1..100')
    if not 3 <= args.samples <= 400 or not 1 <= args.concurrency <= 8:
        parser.error('samples 3..400, concurrency 1..8')
    Path('build').mkdir(exist_ok=True)
    sha = sp.check_output(['git', 'rev-parse', 'HEAD'], text=True).strip()
    with tempfile.TemporaryDirectory(dir='build', prefix='probe-') as name:
        d = Path(name).resolve()
        (d/'nginx.conf').write_text(f"""
daemon off;
pid nginx.pid;
error_log stderr warn;
events {{ worker_connections 128; }}
http {{
    access_log off;
    client_body_temp_path body;
    fastcgi_temp_path fastcgi;
    proxy_temp_path proxy;
    uwsgi_temp_path uwsgi;
    scgi_temp_path scgi;
    server {{
        listen unix:{d}/http.sock;
        server_name main.example.test;
        location ~ ^/assets/r1/[a-zA-Z0-9._-]+[.]css$ {{
            root {d};
            default_type text/css;
        }}
        location / {{ return 404; }}
        location ~ ^/(welcome|guide-[0-9]+)$ {{
            fastcgi_param SCRIPT_FILENAME /repo/tools/performance/request.php;
            fastcgi_param REQUEST_METHOD GET;
            fastcgi_param SCRIPT_NAME /index.php;
            fastcgi_param REQUEST_URI $uri;
            fastcgi_param SERVER_NAME main.example.test;
            fastcgi_param SERVER_PORT 443;
            fastcgi_param HTTPS on;
            fastcgi_param REMOTE_ADDR 127.0.0.1;
            fastcgi_param SERVER_PROTOCOL HTTP/1.1;
            fastcgi_pass unix:{d}/fpm.sock;
        }}
    }}
}}
""")
        with sp.Popen(['nginx', '-p', str(d), '-c', str(d/'nginx.conf'), '-e', 'stderr']) as nginx:
            try:
                fixture = sp.Popen(['scripts/run-qa.sh', 'exec', 'bash', 'tools/performance/http.sh',
                                    '/repo/build/'+d.name, 'browser' if args.browser else 'http', str(args.pages)], stdout=2, start_new_session=True)
                try:
                    deadline = time.monotonic() + 45
                    while not (d/'ready').exists():
                        if fixture.poll() is not None or nginx.poll() is not None or time.monotonic() > deadline:
                            raise RuntimeError('Fixture failed to start')
                        time.sleep(.1)
                    result = measure(d/'http.sock', args.samples, args.concurrency)
                    result['batch'] = json.loads((d/'batch.json').read_text())
                    if result['batch']['pages'] != args.pages:
                        raise ValueError('Unexpected publication size')
                    if args.pages > 1:
                        result['last_page'] = request(d/'http.sock', page=args.pages)
                    if args.postgres:
                        result['postgres'] = request(d/'http.sock', postgres_sha=sha)
                        if result['postgres']['digest'] != result['after_worker']['digest']:
                            raise ValueError('PostgreSQL probe served a different page')
                    if args.browser:
                        result['browser'] = json.loads(sp.check_output([
                            'node', 'tools/performance/browser.cjs', str(d/'http.sock'), result['after_worker']['digest']
                        ], text=True, timeout=35))
                finally:
                    (d/'done').touch()
                    try:
                        code = fixture.wait(timeout=55)
                    except sp.TimeoutExpired:
                        os.killpg(fixture.pid, signal.SIGTERM)
                        try:
                            fixture.wait(timeout=10)
                        except sp.TimeoutExpired:
                            os.killpg(fixture.pid, signal.SIGKILL)
                            fixture.wait()
                        raise
            finally:
                nginx.terminate()
        result.update(sha=sha,
                      lock=hashlib.sha256(Path('composer.lock').read_bytes()).hexdigest(),
                      machine=platform.platform(), cpus=os.cpu_count(), samples=args.samples,
                      profile=f'{args.pages} published page(s), CMS classic, file store, four FPM children',
                      warmup='outbox + one measured GET before series', correct=code == 0, fixture_exit=code)
        budget = ['site_bindings', 'pub_release_heads']
        first_ok = result['after_worker']['tables'] == budget
        last_ok = args.pages == 1 or result['last_page']['tables'] == budget
        result['sql_budget_met'] = first_ok and last_ok and all(
            result[name]['sql'] == [tuple(budget)] for name in ('hot', 'concurrent', 'conditional')
        ) and result['misses']['sql'] == [tuple(budget + ['pub_releases', 'pub_routes', 'cms_documents', 'cms_revisions'])]
        print(json.dumps(result, indent=2))
        if code:
            raise RuntimeError(f'Fixture failed with code {code}')
        if not result['sql_budget_met'] and not args.observe:
            raise SystemExit('Public SQL budget exceeded')


if __name__ == '__main__':
    main()
