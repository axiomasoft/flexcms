"""Disposable PG17 stand. Invoke under the W2 stand.lock as described in tools/release/RESTORE.md."""
import hashlib
import json
import os
from pathlib import Path
import re
import secrets
import shlex
import shutil
import signal
import subprocess as sp
import sys
import tempfile
import time
import xml.etree.ElementTree as ET

BASE = '1b5e7d5540bda056598708c2b5597e11965df3c9'
PRODUCT = 'de6dfd21ef0ec7185837b1bf337f69ab2cc76571'
PREVIOUS = '5141b1224e1170f49aa3367d36a9b01799ff9ec2'
RELEASE = dict(product=PRODUCT, cms='6f7e20e7a6aba6a6c1aec10d6e50e99be2a52d21784e9b9e40f0b6eb5e9aab11',
               store='7d89290ffdbd065a75d628617de8b62315e0c76872ff1ddc399aaa74ebec53ea')
OLD = dict(cms='8c930225a7142e9e72e5a35065b4a1f9b10dd2da580de0bc02cb16d3b041ff29',
           store='e4c3accf4c89e1452bb4b90e35cb47aa803c643eb3bc38293f95e2a3f9517f91')
STATE = Path(os.environ.get('W2_STATE', Path.home()/'.local/state/flexcms/w2'))
PAIR = STATE/'T43/v4/R1'/PRODUCT/'pair'
W1 = Path(os.environ.get('W1', '/tmp/flexcms-w1'))
VENDORS = dict(cms=W1/'T01-r2/test-cms/vendor', store=W1/'T14-r2/test-store/vendor')
PG = os.environ.get('FLEXCMS_PG_IMAGE', 'postgres:17-alpine')
PHP = os.environ.get('FLEXCMS_PHP_IMAGE', 'flexcms-t01:p1')
W2 = '/repo/tests/Acceptance/Wave2/'
T18 = '/repo/tests/Feature/Delivery/ReleaseRecoveryTest.php'
FILES = ['tests/Acceptance/Wave2/'+f for f in ('LocalRestoreTest.php', 'RestoreReleases.php', 'local-restore.py')]
FILES.append('tools/release/RESTORE.md')


def check(ok, why):
    if not ok:
        raise RuntimeError(why)


def output(*args, timeout=180):
    return sp.check_output(args, text=True, timeout=timeout).strip()


def digest(path):
    return hashlib.sha256(Path(path).read_bytes()).hexdigest()


def read(path):
    return json.loads(path.read_bytes())


def emit(path, value):
    temp = path.with_suffix('.writing')
    temp.write_text(json.dumps(value, separators=(',', ':'), ensure_ascii=False)+'\n')
    temp.replace(path)


def inputs():
    check(os.getuid() == os.getgid(), 'expected matching uid and gid')
    check(digest('plan/product-launch/wave2/briefs/T45.md') ==
          '09b76786e6e7f7aa044bebf3a79988c56897578e71caae7bdd939fa92a93cac4', 'brief')
    output('git', 'merge-base', '--is-ancestor', PRODUCT, BASE)
    check(read(PAIR.parent/'handoff.json')['release'] == RELEASE, 'T43 handoff')
    for folder, product, pins in [(PAIR, PRODUCT, RELEASE), (PAIR/'previous', PREVIOUS, OLD)]:
        check((folder/'product.sha').read_text().strip() == product, 'source')
        for profile, vendor in VENDORS.items():
            check(digest(folder/profile/'application.zip') == pins[profile], 'zip '+profile)
            check(digest(folder/profile/'composer.lock') == digest(vendor.parent/'composer.lock') ==
                  digest(Path('profiles')/profile/'composer.lock'), 'lock '+profile)
            check((vendor/'autoload.php').is_file(), 'vendor')
    check((W1/'T01-r2/clean/theme/pnpm-lock.yaml').is_file() and (W1/'commerz-p6/dist').is_dir(), 'RO inputs')
    check(all(Path(f).is_file() and not Path(f).is_symlink() for f in FILES), 'T45 files')


def wait_for(probe, why, seconds=60):
    until = time.monotonic() + seconds
    while not probe():
        check(time.monotonic() < until, why)
        time.sleep(.1)


class Stand:
    def __init__(self, work, profile, repo, sha, logs):
        self.work, self.profile, self.repo, self.sha = work, profile, repo, sha
        self.net = 't45-'+secrets.token_hex(8)
        self.label = 'flexcms.t45='+self.net
        self.backup = work/'backup'
        self.log = logs/(profile+'.log')
        self.ids = {}
        self.health = 0
        self.commands = []
        self.count = 0
        self.run = ['docker', 'run', '--pull=never', '--user=1000:1000', '--cpus=2', '--label', self.label]
        self.pg = ['--memory=1g', '-v', f'{work}/passwd:/etc/passwd:ro',
                   '--tmpfs', '/var/run/postgresql:uid=1000,gid=1000,mode=0755']

    def sql(self, role, query):
        db = 't05_issuer' if role == 'issuer' else 't02_'+role
        return output('docker', 'exec', self.net+'-'+role, 'psql', '-XAtq', '-U', 'postgres', '-d', db,
                      '-v', 'ON_ERROR_STOP=1', '-c', query)

    def ready(self, role):
        def ping():
            return sp.run(['docker','exec',self.net+'-'+role,'pg_isready','-h','127.0.0.1','-U','postgres'],
                          stdout=sp.DEVNULL, timeout=10).returncode == 0
        wait_for(ping, role+' not ready')
        cluster = self.sql(role, "select system_identifier from pg_control_system() "
                           "where current_setting('server_version_num')::int / 10000=17 and not pg_is_in_recovery()")
        check(cluster.isdigit(), 'PG17 primary required')
        return cluster

    def start(self):
        for sub in ['app', 'backup', 'ini', 'source', 'restore', 'wal', 'pgdata', 'control', 'receiver', 'issuer']:
            (self.work/sub).mkdir(mode=0o700)
        for f in ['composer.json', 'composer.lock']:
            shutil.copyfile(self.repo/'profiles'/self.profile/f, self.work/'app'/f)
        (self.work/'ini/limits.ini').write_text('memory_limit=512M\ndisplay_errors=stderr\n')
        passwd = output(*self.run, '--rm', '--network=none', '--entrypoint=cat', PG, '/etc/passwd')
        if not re.search(r'^[^:]+:[^:]*:1000:', passwd, re.M):
            passwd += '\nt45:x:1000:1000:T45:/tmp:/bin/sh'
        (self.work/'passwd').write_text(passwd+'\n')
        for role in ['app','control','receiver','issuer']:
            db = 't05_issuer' if role == 'issuer' else 't02_'+role
            data = self.work/('pgdata' if role == 'app' else role)
            options = ['-v', f'{data}:/var/lib/postgresql/data']
            archive = []
            if role == 'app':
                options += ['-v', f'{self.work}/source:/source', '-v', f'{self.work}/wal:/wal']
                archive = ['-c', 'archive_mode=on', '-c', 'archive_command=test ! -f /wal/%f && cp %p /wal/%f.tmp && mv /wal/%f.tmp /wal/%f']
            output(*self.run, '-d', *self.pg, '--name', self.net+'-'+role, '--network', self.net,
                   '--network-alias', 't45-'+role, *options, '-e', 'POSTGRES_PASSWORD=postgres',
                   '-e', 'POSTGRES_DB='+db, PG, *archive)
        for role in ['app','control','receiver','issuer']:
            self.ids[role] = self.ready(role)
        check(len(set(self.ids.values())) == 4, 'clusters must be independent')
        for role in ['app','control']:
            self.sql(role, """create role site_runtime login password 'Runtime-Test-Password';
                grant pg_read_all_data, pg_write_all_data to site_runtime;
                grant execute on function pg_control_system(), pg_control_checkpoint() to site_runtime""")
        self.sql('app', 'create database t02_other')
        self.log.write_text(f'{self.profile} {self.sha} local PG17 {self.ids}\n')

    def cleanup(self):
        for kind, ls in [('container', ['ps','-aq']), ('network', ['network','ls','-q'])]:
            cmd = ['docker', *ls, '--filter', 'label='+self.label]
            remaining = output(*cmd).split()
            if remaining:
                output('docker', kind, 'rm', *(['-fv'] if kind == 'container' else []), *remaining)
            check(not output(*cmd), 'teardown '+kind)
        with self.log.open('a') as log:
            log.write('teardown=ok\n')

    def base(self):
        name = self.net+'-app'
        output('docker','exec', name,'pg_basebackup','-U','postgres','-X','stream','-c','fast','-D','/source/B0')
        output('docker','exec', name,'pg_verifybackup','/source/B0')
        src = self.work/'source'
        manifest = read(src/'B0/backup_manifest')
        check(str(manifest['System-Identifier']) == self.ids['app'], 'B0 cluster')
        start = manifest['WAL-Ranges'][0]['Start-LSN']
        output('docker','exec', name, 'tar', '-cf', '/source/B0.tar', '-C', '/source/B0', '.')
        # Force a later segment absent from the streamed B0 even for a tiny CMS.
        self.sql('app', "select pg_create_restore_point('after-B0')")
        self.sql('app', 'select pg_switch_wal()')
        return dict(basebackupOk=True, startLsn=start, baseEndLsn=manifest['WAL-Ranges'][0]['End-LSN'],
                    baseBytes=(src/'B0.tar').stat().st_size)

    def archive(self, request):
        for segment in (request['segment'], request['lastSegment']):
            check(re.fullmatch('[A-F0-9]{24}', segment), 'WAL name')
            f = self.work/'wal'/segment
            wait_for(f.is_file, 'WAL missing '+segment)
            check(f.stat().st_size == 16*1024**2, 'incomplete WAL')
        self.segment = request['segment']
        check(not (self.work/'source/B0/pg_wal'/self.segment).exists(), 'gap segment already in B0')
        return dict(walArchived=True, targetSegment=self.segment,
                    walBytes=sum(f.stat().st_size for f in (self.work/'wal').iterdir() if len(f.name)==24))

    def restore(self, request):
        target = request['targetLsn']
        check(re.fullmatch('[0-9A-F]{1,8}/[0-9A-F]{1,8}', target), 'target')
        name = self.net+'-app'
        output('docker','stop', '-t','30', name)
        check(output('docker','inspect','-f','{{.State.Status}}', name) == 'exited', 'source still active')
        output('docker','rm','-v', name)
        restore = self.work/'restore'
        begin = time.monotonic()
        with (self.work/'source/B0.tar').open('rb') as source, (restore/'copy.tar').open('xb') as destination:
            shutil.copyfileobj(source, destination, 1024**2)
            destination.flush()
            os.fsync(destination.fileno())
        copied = time.monotonic()
        options = [*self.pg, '-v', f'{restore}:/restore', '-v', f'{self.work}/wal:/wal:ro']
        segment = self.work/'wal'/self.segment
        held = self.work/'withheld'
        for directory in ['gap','data']:
            data = restore/directory
            data.mkdir(mode=0o700)
            path = '/restore/'+directory
            output(*self.run, '--rm', '--network=none', *options, '--entrypoint=sh', PG,
                   '-ec', 'tar -xf /restore/copy.tar -C "$1"; pg_verifybackup "$1"', 'verify', path)
            (data/'recovery.signal').touch()
            with (data/'postgresql.auto.conf').open('a') as conf:
                conf.write(f"""
archive_mode = off
restore_command = 'cp /wal/%f %p'
recovery_target_lsn = '{target}'
recovery_target_inclusive = on
recovery_target_action = 'promote'
hot_standby = off
""")
            command = [*self.run, *options, '--entrypoint=postgres']
            if directory == 'gap':
                segment.rename(held)
                try:
                    gap = sp.run([*command, '--rm', '--network=none', PG, '-D', path], text=True,
                                 stdout=sp.PIPE, stderr=sp.STDOUT, timeout=90)
                    check(gap.returncode != 0 and self.segment in gap.stdout and
                          'recovery ended before configured recovery target was reached' in gap.stdout and
                          'ready to accept connections' not in gap.stdout, 'unexpected gap result '+gap.stdout[-900:])
                    check(self.sql('control', 'select mode from corex_scope_routes') == 'closed', 'route during gap')
                finally:
                    held.rename(segment)
                gap_done = time.monotonic()
            else:
                unpacked = time.monotonic()
                output(*command, '-d', '--name', name, '--network', self.net, '--network-alias', 't45-app',
                       PG, '-D', path, '-c', 'listen_addresses=*')
                check(self.ready('app') == self.ids['app'], 'wrong app cluster after restore')
        for role in ['receiver','control']:
            check(self.ready(role) == self.ids[role], 'independent cluster changed')
        return dict(walGapBlocked=True, pitrRestored=True, sourceStopped=True,
                    transferMs=round((copied-begin)*1000), gapMs=round((gap_done-copied)*1000),
                    unpackAndVerifyMs=round((unpacked-gap_done)*1000), replayMs=round((time.monotonic()-unpacked)*1000))

    def health_backup(self):
        self.health += 1
        path = '/tmp/health'+str(self.health)
        name = self.net+'-app'
        output('docker','exec',name,'pg_basebackup','-U','postgres','-D',path,'-X','stream','-c','fast')
        output('docker','exec',name,'pg_verifybackup',path)
        temp = self.backup/'manifest.tmp'
        with temp.open('wb') as handle:
            sp.run(['docker','exec',name,'cat',path+'/backup_manifest'], stdout=handle, check=True, timeout=10)
        temp.replace(self.backup/'backup_manifest')

    def php_command(self):
        env = dict(PROFILE=self.profile, CANDIDATE_SHA=self.sha, APP_ENV='testing', CACHE_STORE='array',
                   SESSION_DRIVER='array', APP_KEY='base64:dHR0dHR0dHR0dHR0dHR0dHR0dHR0dHR0dHR0dHR0dHQ=',
                   PHP_INI_SCAN_DIR=':/limits', DB_CONNECTION='pgsql', DB_HOST='t45-app', DB_DATABASE='t02_app',
                   DB_CONTROL_HOST='t45-control', DB_CONTROL_DATABASE='t02_control', T42_BACKUP_DIR='/backup',
                   T16_RECEIVER_PG_HOST='t45-receiver', T16_RECEIVER_PG_DB='t02_receiver',
                   T45_RECEIVER_CLUSTER=self.ids['receiver'], T05_ISSUER_PG_HOST='t45-issuer', T05_ISSUER_PG_DB='t05_issuer',
                   T05_DELIVERED_FLEX_SETUP='/tmp/flex-setup.php', T05_APP_PG_HOST='t45-app', T05_CONTROL_PG_HOST='t45-control',
                   SITES_DEPLOYMENT='t09', SITES_INSTALLER_ID='00000000-0000-7000-8000-000000000004',
                   FLEXCMS_DISPOSABLE_TEST_DB='1', FLEXCMS_DISPOSABLE_DB_MARKER='t02_',
                   FLEXCMS_DISPOSABLE_DBS='t02_app,t02_other,t02_control,t02_receiver')
        for prefix in ['DB_', 'DB_CONTROL_']:
            for k, v in dict(USERNAME='postgres', PASSWORD='postgres', PORT='5432').items():
                env[prefix+k] = v
        for prefix in ['T03', 'T09', 'T11']:
            env[prefix+'_APP_CLUSTER'] = self.ids['app']
            env[prefix+'_CONTROL_CLUSTER'] = self.ids['control']
        args = [*self.run, '--memory=2g', '--network', self.net, '--name', self.net+'-php', '-w', '/app',
                '-v', f'{self.repo}:/repo:ro', '-v', f'{self.work}/app:/app', '-v', f'{VENDORS[self.profile]}:/app/vendor:ro',
                '-v', f'{W1}/commerz-p6/dist:/dist:ro', '-v', f'{W1}/T01-r2/clean/theme:/t01/clean/theme:ro',
                '-v', f'{self.backup}:/backup', '-v', f'{self.work}/ini:/limits:ro','-v', f'{PAIR}:/pair:ro']
        for key, value in env.items():
            args.extend(['-e', key+'='+value])
        return args

    def run_tests(self, control):
        script = """
set -eu
test ! -e /app/installer
sh /repo/tools/release/boot.sh
rm -f bootstrap/cache/config.php
export PROFILE_PLAN_SHA256=$(sha256sum bootstrap/plan.json | cut -d' ' -f1)
if [ "$PROFILE" = store ]; then
    php -d memory_limit=512M /repo/tools/release/BuildSetup.php --fixture-trust --output=/tmp/flex-setup.php >/dev/null
fi
for p in extensions studio-pickup; do ln -s "/repo/packages/$p" "packages/$p"; done
php -d memory_limit=512M artisan modules:compile
"""
        cases = [(T18, 'testStandBIsolatedRecoveryReplayN05N15AndOperatorGate')] if control else [
            (W2+'LocalRestoreTest.php', ''), (T18, ''), (W2+'DeploymentHealthTest.php', '')]
        if not control and self.profile == 'store':
            cases.append((W2+'OutboxEpochFenceTest.php', ''))
        for path, selection in cases:
            name = Path(path).stem
            args = ['php','-d','memory_limit=512M','vendor/bin/phpunit','-c','/repo/phpunit.xml',path]
            if selection:
                args.extend(['--filter',selection])
            args.extend(['--fail-on-empty-test-suite','--fail-on-skipped','--log-junit','/backup/'+name+'.xml'])
            prefix = ''
            if path == T18 or name == 'LocalRestoreTest':
                prefix = 'QUEUE_CONNECTION=sync '
            if path == T18 and not control:
                script += 'test -s /backup/store.json\n'
                prefix += 'T18_PITR_REPORT=/backup/store.json '
            command = prefix+shlex.join(args)
            self.commands.append(command)
            script += 'echo '+shlex.quote(command)+'\n'+command+'\n'
            # Check tickets before the next PHPUnit fixture is allowed to reset its databases.
            script += """php -d memory_limit=512M -r '
$db = new PDO("pgsql:host=t45-control;dbname=t02_control","postgres","postgres");
$q = $db->prepare("select count(*) from corex_scope_tickets where state in (?,?,?)");
$q->execute(["outstanding","unknown","conflicting"]);
if ((int)$q->fetchColumn() !== 0) exit(1);
echo "openTickets=0\\n";'
"""
            if name == 'LocalRestoreTest' and self.profile == 'store':
                script += 'cp /backup/pitr.json /backup/store.json\n'
        if self.profile == 'cms':
            shutil.copyfile(self.log.parent/'store.json', self.backup/'store.json')
        with self.log.open('a') as log:
            runner = sp.Popen([*self.php_command(), PHP, 'sh', '-ec', script], stdout=log, stderr=sp.STDOUT)
            try:
                deadline = time.monotonic()+2400
                stages = [] if control else ['base','archive','restore']
                while runner.poll() is None:
                    check(time.monotonic() < deadline, 'stand timeout')
                    if stages and (self.backup/(stages[0]+'.request')).exists():
                        stage = stages.pop(0)
                        request = read(self.backup/(stage+'.request'))
                        result = self.base() if stage == 'base' else getattr(self, stage)(request)
                        emit(self.backup/(stage+'.json'), result)
                    request = self.backup/'request'
                    if request.exists():
                        request.unlink()
                        self.health_backup()
                    time.sleep(.1)
                check(runner.returncode == 0 and not stages, f'failed, see {self.log}')
            finally:
                if runner.poll() is None:
                    runner.terminate()
                    runner.wait(timeout=15)
        check(self.health == (0 if control else 2), 'DeploymentHealth backups')
        for path, selection in cases:
            junit = ET.parse(self.backup/(Path(path).stem+'.xml'))
            tests = junit.findall('.//testcase')
            check(tests and not any(junit.findall('.//'+k) for k in ['failure','error','skipped']), 'JUnit '+path)
            if path == T18 and not control:
                check(len(tests) == 5 and any(t.get('name') == 'testPhysicalPitrStandVerification' for t in tests),
                      'missing T18 report verification')
            self.count += len(tests)
        if control:
            check(self.count == 1, 'control selection')
            return
        facts = read(self.backup/'pitr.json')
        check(facts['profile'] == self.profile and facts['scope'] == 'local', 'profile')
        check(all(facts[k] is True for k in ['basebackupOk','walArchived','pitrRestored','walGapBlocked','sourceStopped'])
              and facts['lateRevocationPresentBeforeReplay'] is False, 'physical proof')
        check(facts['restoredOrderCount'] == (2 if self.profile == 'store' else 0)
              and facts['documents'] == 2 and facts['forms'] == 1, 'business probes')
        check(0 < facts['rtoSeconds'] <= 1800 and 0 <= facts['writePauseSeconds'] <= 120, 'timing')
        check(all(facts[k] == 0 for k in ['lostOrders','newPosts','openTickets']), 'outcomes')
        check(read(self.backup/'store.json') == (facts if self.profile == 'store' else read(self.log.parent/'store.json')),
              'T18 report changed')
        emit(self.log.with_suffix('.json'), facts)


def execute(profile, repo, sha, logs, control=False):
    with tempfile.TemporaryDirectory(prefix='flexcms-T45-') as temp:
        work = Path(temp)
        check(shutil.disk_usage(work).free >= 4*1024**3, 'need 4 GiB free')
        stand = Stand(work, profile, repo, sha, logs)
        output('docker','network','create','--internal','--label',stand.label,stand.net)
        try:
            stand.start()
            stand.run_tests(control)
        finally:
            stand.cleanup()
        return dict(command=' && '.join(stand.commands), count=stand.count, result='pass', log=stand.log.name)


def main():
    os.umask(0o077)
    check(len(sys.argv) == 2 and sys.argv[1] in ['inputs','control','candidate'], 'inputs | control | candidate')
    mode = sys.argv[1]
    inputs()
    if mode == 'inputs':
        print('T45 pinned inputs OK')
        return
    # The caller holds the same exclusive lock until the last container has been removed.
    lock = (STATE/'stand.lock').stat()
    check(any(f' {os.getppid()} ' in line and 'FLOCK' in line and 'WRITE' in line and
              f':{lock.st_ino} ' in line for line in Path('/proc/locks').read_text().splitlines()), 'run via flock -x')
    for image, pin in [(PHP,'d8f0e5987a3a1f7fd7cbb6bde59d7dcb996a20c921e56f3b400551fd13b69be0'),
                       (PG,'69bacad2d537e24ac7f3e54cf875c3f0c2e8a985a40db3f63d27ab777748cd67')]:
        check(output('docker','image','inspect','--format','{{.Id}}',image) == 'sha256:'+pin, 'wrong image '+image)
    head = output('git','rev-parse','HEAD')
    root = STATE/'T45/v3/R1'
    root.mkdir(parents=True, exist_ok=True)
    logs = Path(tempfile.mkdtemp(prefix='.'+mode+'-',dir=root))
    print('T45 logs', logs, flush=True)
    if mode == 'control':
        output('docker', 'run', '--rm', '--pull=never', '--network=none', '--user=1000:1000',
               '-v', f'{Path.cwd()}:/repo:ro', '-w', '/repo', PHP, 'sh', '-ec',
               'for file do php -d memory_limit=512M -l "$file"; done', 'lint', *FILES[:2])
        with tempfile.TemporaryDirectory(prefix='t45-base-') as repo:
            with sp.Popen(['git','archive',BASE], stdout=sp.PIPE) as snapshot:
                sp.run(['tar','-x','-C',repo],stdin=snapshot.stdout,check=True)
                check(snapshot.wait() == 0, 'base snapshot')
            execute('store', Path(repo), BASE, logs, True)
        print('control passed', BASE, logs/'store.log')
        return
    target = root/head
    check(output('git','show','-s','--format=%P',head) == BASE and not output('git','status','--porcelain'), 'candidate')
    check(set(output('git','diff','--name-only',BASE,head).splitlines()) <= set(FILES), 'unexpected paths')
    check(not target.exists(), 'immutable handoff already exists')
    tests = {}
    for profile in ['store','cms']:
        tests[profile] = execute(profile, Path.cwd(), head, logs)
        tests[profile]['log'] = str(target/tests[profile]['log'])
    check(output('git','rev-parse','HEAD') == head and not output('git','status','--porcelain'), 'tree changed')
    facts = [read(logs/(p+'.json')) for p in ['cms','store']]
    handoff = dict(BASE_SHA=BASE, CANDIDATE_SHA=head, inputs={'T43':PRODUCT}, release=RELEASE,
                   profiles=['cms','store'], tests=tests, deferred=[], physicalPitr=True, teardown='ok',
                   scope='local', reports={p:str(target/(p+'.json')) for p in ['cms','store']},
                   stand=dict(media=output('findmnt','-n','-o','SOURCE,FSTYPE','-T',tempfile.gettempdir()),
                              cpuPerContainer=2, pgMiB=1024, phpContainerMiB=2048, phpMiB=512),
                   wiring='T43 → ReconcileRelease → EmergencySwitch. PG17 B0 + WAL → ReconcileRecovery → GET → RecoveryReadiness.',
                   checks=dict(S='Separate app/control/receiver. One reservation. Local only.',
                               P='Two orders, documents, GD and submission. Ceil of worst local measurements.',
                               N='Missing target segment fails PG startup. Missing C10 checkpoint keeps route closed.',
                               X='Stale job, session and signed reply rejected. Revoked use, price and receipts checked.',
                               B='Interrupted before reopen. Same reservation, idempotent replay, measured tail.',
                               I='T18 with Store PITR report and DeploymentHealth on both. OutboxEpochFence on Store.'))
    for key in ['rtoSeconds','writePauseSeconds','lostOrders','newPosts','openTickets']:
        handoff[key] = max(f[key] for f in facts)
    emit(logs/'handoff.json', handoff)
    logs.rename(target)
    print((target/'handoff.json').read_text())


if __name__ == '__main__':
    signal.signal(signal.SIGTERM, lambda *_: sys.exit(143))
    signal.signal(signal.SIGHUP, lambda *_: sys.exit(129))
    main()
