<?php

declare(strict_types=1);

namespace Tests\Feature\Delivery;

use FlexCMS\Delivery\Installation\ReleaseFiles;
use FlexCMS\Delivery\Schema\DisposableDatabaseGuard;
use Illuminate\Database\PostgresConnection;
use FlexCMS\Delivery\Installation\{InstallFailure, Step};
use Illuminate\Testing\TestResponse;
use Illuminate\Http\Response;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Publisher\{PublisherKeyring, PublisherStore, TestReleasePackager};

require_once dirname(__DIR__, 3).'/packages/delivery/src/Installation/load.php';
require_once dirname(__DIR__, 3).'/packages/delivery/src/Schema/autoload.php';
foreach (['PublisherKeyring', 'PublisherStore', 'TestReleasePackager'] as $helper) {
    require_once dirname(__DIR__, 2).'/Support/Publisher/'.$helper.'.php';
}

final class InstallResumeTest extends TestCase
{
    private string $root;
    private array $input;
    private Process $server;
    private string $profile;
    private PublisherStore $publisher;

    private function db(string $name = 'app'): PostgresConnection
    {
        $host = $name === 'copy' ? 'app' : $name;
        return new PostgresConnection(new \PDO("pgsql:host=t06-$host;dbname=t06_$name", 'postgres', 'postgres'));
    }

    private int $leaks = 0;
    private function start(): void
    {
        ini_set("memory_limit", "512M");
        $profile = $this->profile = getenv('PROFILE');
        $product = $profile === 'store' ? 'flexstore' : 'flexcms';
        $this->root = $dir = sys_get_temp_dir().'/resume-'.bin2hex(random_bytes(5));
        mkdir($dir, 0700);
        $this->publisher = $store = PublisherStore::connectPgsql(getenv('T05_ISSUER_PG_HOST'), 5432, 't05_issuer', 'postgres', 'postgres');
        $store->resetSchema();
        $keyring = PublisherKeyring::deterministicTestFixture();
        $keyring->saveToFile("$dir/keyring.json");
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->server = new Process([PHP_BINARY, '-S', $address, dirname(__DIR__, 2).'/Issuer/server.php'], null,
            ['T05_ISSUER_KEYRING_FILE' => "$dir/keyring.json"]);
        $this->server->start();
        $zip = new \ZipArchive();
        $archive = glob("/t03/artifacts/$profile/*/application.zip")[0];
        $handoff = json_decode(file_get_contents('/t03/handoff.json'), true);
        self::assertSame($handoff['profiles'][$profile]['releaseArtifacts']['checksums']['application.zip'], hash_file('sha256', $archive));
        self::assertTrue($zip->open($archive));
        $files = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        $zip->close();
        $lock = file_get_contents('/t01/clean/theme/pnpm-lock.yaml');
        self::assertSame(json_decode(file_get_contents(dirname($archive).'/assets.json'), true)['lock'], hash('sha256', $lock));
        $files = ReleaseFiles::compose($files, $keyring->trustRoots(), $lock);
        $files['database/migrations/2026_12_15_000001_create_dlv_install_marker_table.php'] = '';
        $release = TestReleasePackager::buildSignedRelease($keyring, $dir, 'b1', $product, $profile, 1, extraFiles: $files);
        $envelope = json_decode($release['manifestEnvelope'],true);
        $payload = json_decode(base64_decode($envelope['payloadB64']),true);
        $payload['sourceCommit'] = getenv('CANDIDATE_SHA');
        $release['manifestEnvelope'] = $keyring->signEnvelope('release',$payload);
        $export = getenv('INSTALL_ARCHIVES');
        if ($export) {
            $output = "$export/$profile";
            mkdir($output,0700,true);
            copy($release['archivePath'],$output.'/application.zip');
            file_put_contents($output.'/manifest.json',$release['manifestEnvelope']);
        }
        $store->seedRelease('b1', $product, $profile, null, $release['artifactDigest'], $release['archivePath'], $release['manifestEnvelope'], null);
        $this->input = ['profile'=>$profile, 'product'=>$product, 'desiredRelease'=>'b1', 'testMode'=>true,
            'catalogBaseUrl'=>"http://$address", 'issuerBaseUrl'=>"http://$address"];
    }

    private function fresh(string $id): void
    {
        $host = $this->root.'/'.$id;
        mkdir($host.'/private', 0700, true);
        $domain = "$id.example.test";
        $key = bin2hex(random_bytes(16));
        $this->publisher->seedLicense("lic-$id", $key, $this->input['product'], $this->profile, $domain, ['b1']);
        $this->input = array_merge($this->input, ['targetDir'=>$host, 'domain'=>$domain, 'activationKey'=>$key,
            'adminEmail'=>"contact-$id@$domain", 'adminPassword'=>bin2hex(random_bytes(18))]);
        $runtime = ['format'=>'runtime.v1'];
        foreach (['control','app'] as $name) {
            $db = $this->db($name);
            DisposableDatabaseGuard::fromEnvironment()->resetPublicSchema($db, "t06_$name");
            $db->statement("grant usage on schema public to public");
            $this->input[$name.'Db'] = ['host'=>"t06-$name", 'port'=>5432, 'database'=>"t06_$name", 'username'=>'postgres',
                'password'=>'postgres', 'marker'=>"volume-$name"];
            $db->disconnect();
            $runtime[$name] = ['username'=>'site_runtime', 'password'=>'Runtime-Test-Password'];
        }
        file_put_contents("$host/private/runtime.json", json_encode($runtime));
        chmod("$host/private/runtime.json", 0600);
        copy(getenv('T05_DELIVERED_FLEX_SETUP'), "$host/flex-setup.php");
    }

    private function setupCommand(bool $only): array
    {
        $process = new Process([PHP_BINARY, 'flex-setup.php', 'install', '--profile='.$this->profile, '--domain='.$this->input['domain'],
            ...($only ? ['--stage0-only'] : [])], $this->input['targetDir']);
        $process->setInput(json_encode($this->input));
        $process->run();
        $out = $process->getOutput().$process->getErrorOutput();
        $this->clean($out);
        self::assertTrue($process->isSuccessful(), $out);
        return json_decode($out, true, flags: JSON_THROW_ON_ERROR);
    }

    private function clean(string $output): void
    {
        foreach ([$this->input['activationKey'],$this->input['adminPassword'],$this->input['adminEmail'],'Runtime-Test-Password', ...$this->secrets] as $secret) {
            $this->leaks += substr_count($output,$secret);
            self::assertSame(0,$this->leaks,'secret in output');
        }
    }

    private function runStep(string $fault = '', string $expected = '', string $class = InstallFailure::class): array
    {
        $path = $this->root.'/trace';
        file_put_contents($path, '');
        $loc = new \FlexCMS\Delivery\Bootstrap\Data\InstallLocation($this->input['targetDir']);
        $s = $this->state;
        $lock = new \FlexCMS\Delivery\Bootstrap\ReleaseLock();
        $handle = $lock->acquire($loc, $s['operationId']);
        try {
            $child = new Process([PHP_BINARY, '-d', 'auto_prepend_file='.__DIR__.'/Observe.php', 'artisan','flexcms:install-stage1',
                '--operation-id='.($fault === 'argument' ? 'other' : $s['operationId']), '--config-ref='.$loc->sharedConfigPath(), '--state-dir='.$loc->privateDir,
                '--tree-digest='.$s['verifiedTreeDigest'], '--release-id='.$s['desiredRelease']], $s['verifiedTreePath'],
                ['INSTALL_TRACE'=>$path, 'INSTALL_INTERRUPT'=>$fault, 'FLEXCMS_LOCK_TOKEN'=>$handle->token, 'FLEXCMS_OPERATION_ID'=>$s['operationId'],
                'FLEXCMS_CONFIG_REF'=>$loc->sharedConfigPath(),'FLEXCMS_PRIVATE_STATE_DIR'=>$loc->privateDir,
                'FLEXCMS_TREE_DIGEST'=>$s['verifiedTreeDigest'],'FLEXCMS_RELEASE_ID'=>$s['desiredRelease'],
                'PROFILE'=>false, 'PROFILE_PLAN_SHA256'=>false, 'APP_ENV'=>false, 'APP_KEY'=>false,
                'DB_HOST'=>false, 'LOG_CHANNEL'=>false, 'SITES_INSTALLER_ID'=>false, 'SITES_DEPLOYMENT'=>false]);
            $child->run();
            $out = $child->getOutput().$child->getErrorOutput();
            $this->clean($out);
            $trace = file_get_contents($path);
            $this->clean($trace);
            $this->trace = array_map(fn ($row) => json_decode($row, true, flags: JSON_THROW_ON_ERROR), file($path));
            $data = json_decode($child->getOutput(), true);
            self::assertSame($expected === '' ? 0 : 1, $child->getExitCode(), $out);
            self::assertSame($expected === '', $data['ok'] ?? null, $out);
            if ($expected !== '') {
                self::assertSame([$class,$expected], [$data['class'] ?? '',$data['error'] ?? '']);
            }
            return $data;
        } finally {
            $lock->release($handle);
        }
    }

    private array $trace = [];
    private array $state;
    private array $copyResult;
    private array $observers = [];
    private array $evidence = [];
    private array $secrets = [];

    private function cycle(?\Closure $inspect = null): array
    {
        gc_collect_cycles();
        $guard = DisposableDatabaseGuard::fromEnvironment();
        $copies = [];
        try {
            foreach (['control','app'] as $name) {
                $db = $this->db($name);
                $guard->assertDisposable($db, "t06_$name");
                $db->disconnect();
                $nameCopy = "t06_cycle_$name";
                $operator = new \PDO("pgsql:host=t06-$name;dbname=postgres", 'postgres', 'postgres');
                $operator->exec("create database $nameCopy template t06_$name");
                $copy = new PostgresConnection(new \PDO("pgsql:host=t06-$name;dbname=$nameCopy", 'postgres', 'postgres'));
                $guard->assertDisposable($copy, $nameCopy);
                $copy->disconnect();
                $copies[$nameCopy] = $operator;
            }
            if ($inspect) {
                $inspect();
            }
            $proc = new Process([PHP_BINARY, __DIR__.'/Cycle.php', $this->input['targetDir']], $this->state['verifiedTreePath']);
            $proc->run();
            $this->clean($proc->getOutput().$proc->getErrorOutput());
            self::assertTrue($proc->isSuccessful(), $proc->getOutput().$proc->getErrorOutput());
            $report = json_decode($proc->getOutput(), true);
            self::assertSame([2,3,4,'open',true,1], array_slice($report,0,6));
            self::assertNotSame($report[6],$report[7]);
            return $report;
        } finally {
            foreach ($copies as $name=>$operator) {
                $operator->exec("drop database $name");
            }
        }
    }

    private function snapshot(): array
    {
        $snapshot = [];
        $this->observers = [];
        foreach (['app','control'] as $name) {
            $db = $this->db($name);
            $this->observers[$name] = $db->scalar('select pg_backend_pid()');
            $snapshot['ddl'][$name] = $db->scalar("select has_schema_privilege('site_runtime','public','create')");
            $tables = $db->select("select tablename from pg_tables where schemaname='public' order by tablename");
            $snapshot[$name] = [];
            foreach ($tables as $table) {
                $rows = $db->table($table->tablename)->get()->map(fn ($row) => hash('sha256', json_encode($row, JSON_THROW_ON_ERROR)))->sort()->values()->all();
                $snapshot[$name][$table->tablename] = $rows;
            }
            if ($name === 'app' && isset($snapshot[$name]['dlv_steps'])) {
                $snapshot['steps'] = $db->table('dlv_steps')->orderBy('step')
                    ->get(['installation_id','operation_id','step','site_id','input_hash','attempt','stage','postcondition_digest','error_code'])->all();
                $snapshot['steps'] = array_map(fn ($row) => (array)$row, $snapshot['steps']);
            }
            if ($name === 'control' && isset($snapshot[$name]['corex_scope_tickets'])) {
                $snapshot['tickets'] = $db->table('corex_scope_tickets')->orderBy('ticket_id')->pluck('state')->all();
                self::assertSame([], array_values(array_intersect($snapshot['tickets'],['outstanding','unknown','conflicting'])));
            }
            $db->disconnect();
        }
        $root = $this->input['targetDir'];
        foreach (['private/state.json','private/install.key','private/schema-intent.json','private/topology.json','private/runtime.json',
            'private/host.json','private/verified/receipt.json','private/verified/manifest.json','private/verified/tree-inventory.json',
            'shared/secrets/app.key','shared/config/installation.json','shared/secrets/admin-bootstrap.json','shared/secrets/db-credentials.json'] as $path) {
            clearstatcache();
            $file = "$root/$path";
            $snapshot['files'][$path] = is_file($file) ? [fileperms($file) & 0777,is_readable($file) ? hash_file('sha256',$file) : 'unreadable'] : 'absent';
        }
        $snapshot['stagingMode'] = fileperms("$root/private/staging") & 0777;
        $snapshot['current'] = is_link("$root/current") ? readlink("$root/current") : 'closed';
        return $snapshot;
    }

    private function record(string $case, array $before, array $result, string $expected, array $rollback = []): array
    {
        $after = $this->snapshot();
        $trace = $this->trace;
        $this->trace = [];
        $root = $this->input['targetDir'];
        foreach ([$root.'/private/setup.log', ...glob($root.'/shared/storage/logs/*.log')] as $path) {
            $this->clean(file_get_contents($path));
        }
        $this->clean($this->server->getOutput().$this->server->getErrorOutput());
        $this->clean(json_encode($this->publisher->pdo()->query('select * from pub_audit_events')->fetchAll()));
        foreach (['shared/secrets/app.key','private/install.key'] as $path) {
            self::assertSame($before['files'][$path], $after['files'][$path]);
        }
        foreach (['sit_users','sit_sites','sit_domains','aut_role_assignments','dlv_installations','dlv_receipts'] as $table) {
            $initial = $before['app'][$table] ?? [];
            $final = $after['app'][$table] ?? [];
            self::assertLessThanOrEqual(1, count($final));
            if ($initial !== []) {
                self::assertSame($initial,$final);
            }
        }
        $contexts = array_column($trace,'context');
        if ($contexts) {
            self::assertSame([[false,false,false,false,'pgsql',0]], $contexts);
        }
        $http = [];
        foreach ($trace as $event) {
            if (isset($event['blocked'])) {
                self::assertTrue($event['blocked']);
                self::assertNotSame($event['writer'],$event['owner']);
                self::assertSame(['PDOException 55P03',0],[$event['outcome'],$event['exit']]);
            }
            if (isset($event['inside'])) {
                $sessions = array_map(fn ($where) => $event[$where]['pid'], ['inside','second','outside']);
                self::assertCount(3,array_unique($sessions));
                self::assertEqualsCanonicalizing($sessions,$event['active']);
                self::assertNotContains($this->observers['app'],$sessions);
                foreach (['users','sites','roles','markers','steps','receipts'] as $field) {
                    self::assertSame($event['outside'][$field],$event['second'][$field]);
                }
                $delta = match ($event['point']) {
                    'saved.marker'=>'markers','saved.site'=>'sites','saved.admin'=>'users','saved.role'=>'roles',default=>null,
                };
                $session = ['pid'=>$event['inside']['pid'],'xid'=>$event['inside']['xid']];
                $writes = array_values(array_filter($trace, fn ($row) => ($row['session'] ?? null) === $session));
                self::assertContains('dlv_steps',array_column($writes,'write'));
                if ($delta !== null) {
                    self::assertSame(1,$event['inside']['steps']-$event['outside']['steps']);
                    self::assertContains(match ($delta) {
                        'markers'=>'dlv_installations', 'users'=>'sit_users','sites'=>'sit_sites','roles'=>'aut_role_assignments',
                    },array_column($writes,'write'));
                    self::assertSame(0,$event['outside'][$delta]);
                    self::assertSame(1,$event['inside'][$delta]);
                }
                if (!in_array($event['point'], ['saved.marker','saved.route'],true)) {
                    self::assertSame(1,$event['outstanding']);
                }
            }
            if (isset($event['http'])) {
                [$method,$url,$status,$html] = $event['http'];
                $response = TestResponse::fromBaseResponse(new Response($html,$status));
                $route = $method.' '.parse_url($url, PHP_URL_PATH);
                if (parse_url($url,PHP_URL_HOST) === 'foreign.invalid') {
                    $response->assertStatus(404);
                } else {
                    self::assertSame($this->input['domain'],parse_url($url,PHP_URL_HOST));
                    match ($route) {
                        'GET /_environment' => $response->assertStatus(200)->assertSee('fpm-fcgi'),
                        'GET /' => $response->assertStatus(200)->assertSee('<!doctype html>',false)->assertSee('href="/admin/login"',false),
                        'GET /admin/login' => $response->assertStatus(200)->assertSee('<form method="post" action="/admin/login">',false)
                            ->assertSee('name="login_key"',false)->assertSee('type="password"',false)->assertSee('<button>Войти</button>',false),
                        'POST /admin/login' => $response->assertStatus(302),
                        'GET /admin' => $response->assertStatus(200)->assertSee('<main>',false)->assertSee('<h1>Sites</h1>',false),
                        'GET /install' => $response->assertStatus(403)->assertSee('<main>',false)->assertDontSee('<form',false),
                    };
                }
                if ($html !== '' && str_contains($html,'<')) {
                    $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
                    foreach ($document->querySelectorAll('input[name="_token"],meta[name="csrf-token"]') as $element) {
                        $value = $element->getAttribute('value') ?? $element->getAttribute('content');
                        self::assertNotEmpty($value);
                        $html = str_replace($value,'[redacted]', $html);
                    }
                }
                $http[] = [$method,$url,$status,hash('sha256',$html),$html];
            }
        }
        $trace = array_values(array_filter($trace, fn ($item) => !isset($item['http'])));
        $cycle = !empty($after['control']['corex_scope_routes']) ? $this->cycle() : ['unregistered'];
        $observers = $this->observers;
        unset($result['stage1CommitToken']);
        $this->evidence[$case] = compact('before','after','trace','result','expected','cycle','observers','http','rollback');
        fwrite(STDOUT, "$case ".($result['error'] ?? $result['stage'] ?? 'passed')."\n");
        return $after;
    }

    public function testArtisanRequiresParentLockAndResumesEachOwner(): void
    {
        $this->start();
        $this->fresh('resume');
        $tree = $this->setupCommand(true)['verifiedTreePath'];
        $this->bind();
        $before = $this->snapshot();
        $child = new Process([PHP_BINARY,'artisan','flexcms:install-stage1'], $tree);
        $child->run();
        self::assertSame(1, $child->getExitCode());
        $error = json_decode($child->getOutput(),true);
        self::assertSame([InstallFailure::class,'lock_required'], [$error['class'],$error['error']]);
        self::assertSame($before,$this->record('no-lock',$before,$error,'lock_required'));

        $points = ['before.preflight','after.preflight','before.control','during.ddl','effect.control','after.control',
            'before.app','effect.app','after.app'];
        foreach (Step::cases() as $step) {
            $points[] = 'before.'.$step->value;
            if ($step === Step::Module) {
                $points[] = 'intent.module';
            }
            $points[] = 'effect.'.$step->value;
            if ($step === Step::Admin) {
                $points[] = 'split';
            }
            $points[] = 'saved.'.$step->value;
            $points[] = 'after.'.$step->value;
        }
        array_push($points,'before.seed','after.seed','before.current','after.current','before.probe','after.probe','before.ready');
        foreach ($points as $point) {
            $before = $this->snapshot();
            if ($point === 'before.control') {
                $this->beforeMigration();
            }
            $expected = $point === 'split' ? 'split_connection' : 'interrupt';
            $result = $this->runStep($point, $expected);
            $after = $this->record($point,$before,$result,$expected);
            if (str_starts_with($point,'saved.') || in_array($point,['split','during.ddl','effect.marker','effect.site','effect.admin','effect.role'],true)) {
                self::assertSame($before['app'],$after['app']);
                self::assertSame($before['control']['corex_scope_routes'] ?? [], $after['control']['corex_scope_routes'] ?? []);
            }
        }
        $before = $this->snapshot();
        $result = $this->runStep();
        self::assertFalse($result['ready']);
        $after = $this->record('resumed',$before,$result,'closed');
        self::assertSame($before,$after);
        self::assertCount(count(Step::cases()),$after['app']['dlv_steps']);
        self::assertCount(1,$after['app']['sit_users']);
        self::assertCount(1,$after['app']['aut_role_assignments']);
        $this->cycle(function () use ($after) {
            $copy = new PostgresConnection(new \PDO('pgsql:host=t06-app;dbname=t06_cycle_app', 'postgres','postgres'));
            $marker = $copy->table('dlv_installations')->first();
            self::assertSame($after['app']['dlv_installations'],[hash('sha256',json_encode($marker))]);
            $result = $this->runStep('copy','connection_identity');
            self::assertEquals($marker,$copy->table('dlv_installations')->first());
            self::assertSame([],array_column($this->trace,'migration'));
            self::assertSame([],array_column($this->trace,'write'));
            $result['clone'] = $copy->scalar('select current_database()');
            $result['marker'] = hash('sha256',json_encode($marker));
            $copy->disconnect();
            $this->copyResult = $result;
        });
        self::assertSame($after,$this->record('copy',$after,$this->copyResult,'connection_identity'));
        self::assertSame($after,$this->record('original',$after,$this->runStep(),'closed'));
        self::assertSame($after,$this->record('argument',$after,$this->runStep('argument','argument_mismatch'),'argument_mismatch'));
        $this->negative();
        $this->cleanInstall();
        $dir = getenv('INSTALL_EVIDENCE');
        if ($dir) {
            $this->clean(json_encode($this->evidence, JSON_THROW_ON_ERROR));
            file_put_contents($dir.'/'.$this->profile.'.json',json_encode(['profile'=>$this->profile,'sha'=>getenv('CANDIDATE_SHA'),
                'cases'=>$this->evidence, 'leaks'=>$this->leaks],JSON_THROW_ON_ERROR));
        }
    }

    private function beforeMigration(): void
    {
        $db = $this->db();
        DisposableDatabaseGuard::fromEnvironment()->assertDisposable($db,'t06_app');
        $before = $this->snapshot();
        $db->beginTransaction();
        try {
            $db->select('select pg_advisory_xact_lock(hashtext(?))',[\FlexCMS\Delivery\Installation\PlanInstall::LOCK]);
            $result = $this->runStep('', 'install_busy');
            self::assertTrue($db->getPdo()->inTransaction());
            self::assertSame([],array_column($this->trace,'migration'));
        } finally {
            $db->rollBack();
        }
        self::assertSame($before,$this->record('busy',$before,$result,'install_busy'));
        $this->refuse('nonempty','schema_drift',fn () => $db->statement('create table foreign_data(id integer)'),
            fn () => $db->statement('drop table foreign_data'));
        $this->refuse('privileged','runtime_ddl',fn () => $db->statement('grant create on schema public to site_runtime'),
            fn () => $db->statement('revoke create on schema public from site_runtime'));
        $db->disconnect();
    }

    private function bind(): void
    {
        $root = $this->input['targetDir'];
        $this->state = json_decode(file_get_contents("$root/private/state.json"), true);
        $this->secrets = [trim(file_get_contents("$root/shared/secrets/app.key")),
            json_decode(file_get_contents("$root/private/install.key"), true)['secretKeyB64']];
    }

    private function cleanInstall(): void
    {
        $first = $this->snapshot();
        $this->fresh('clean');
        $this->setupCommand(true);
        $this->bind();
        $before = $this->snapshot();
        self::assertNotSame($first['files']['shared/secrets/app.key'],$before['files']['shared/secrets/app.key']);
        $done = $this->record('clean',$before,$this->setupCommand(false),'handed_off');
        self::assertCount(1,$done['app']['sit_users']);
        self::assertCount(1,$done['app']['aut_role_assignments']);
        $again = $this->record('repeat',$done,$this->setupCommand(false),'handed_off');
        self::assertSame($done['app'],$again['app']);
        self::assertSame($done['control'],$again['control']);
    }

    private function refuse(string $case, string $error, \Closure $change, \Closure $undo,
        string $class = InstallFailure::class, string $fault = ''): void
    {
        $before = $this->snapshot();
        $change();
        $dirty = $this->snapshot();
        self::assertNotSame($before,$dirty,$case);
        try {
            $result = $this->runStep($fault,$error,$class);
            self::assertSame([],array_column($this->trace,'migration'));
            $refused = $this->snapshot();
            self::assertSame($dirty,$refused,$case);
        } finally {
            $undo();
        }
        self::assertSame($before,$this->record($case,$before,$result,$error,['dirty'=>$dirty,'refused'=>$refused]));
    }

    private function negative(): void
    {
        $root = $this->input['targetDir'];
        $guard = new DisposableDatabaseGuard('testing','',['t06_app']);
        $before = $this->snapshot();
        $guarded = $this->db();
        try {
            $guard->resetPublicSchema($guarded, 't06_app');
            self::fail('reset without marker');
        } catch (\FlexCMS\Delivery\Schema\Exceptions\UnsafeDatabaseResetException $e) {
            $guarded->disconnect();
            self::assertSame('disposable_guard_marker',$e->errorCode);
            self::assertSame($before, $this->record('reset-guard',$before,['class'=>$e::class,'error'=>$e->errorCode],$e->errorCode));
        }
        foreach ([
            'intent'=>['private/state.json','intent_hash',['intentHash'=>str_repeat('a',64)]],
            'inventory'=>['private/verified/tree-inventory.json','inventory',['unexpected'=>'forbidden']],
            'journal-extra'=>['private/schema-intent.json','schema_intent',['extra'=>1]],
            'stale-stage'=>['private/state.json','stage0_state',['stage'=>'handed_off']],
            'sequence'=>['private/state.json','release_evidence',['sequenceDigests'=>array_map(fn () => str_repeat('2',64),$this->state['sequenceDigests'])]],
            'commit-token'=>['private/state.json','commit_token',['stage1CommitToken'=>str_repeat('a',64)]],
            'config'=>['shared/config/installation.json','configuration',['domain'=>'other.example.test']],
            'extra-admin'=>['shared/secrets/admin-bootstrap.json','document_shape',['role'=>'admin']],
            'wrong-admin'=>['shared/secrets/admin-bootstrap.json','admin_input',['operationId'=>'wrong']],
            'password'=>['shared/secrets/admin-bootstrap.json','schema_intent',['adminPassword'=>bin2hex(random_bytes(10))]],
            'runtime-ddl'=>['private/runtime.json','database_credentials',['app'=>['username'=>'postgres','password'=>'postgres']]],
            'foreign-host'=>['shared/secrets/db-credentials.json','database_credentials',['app'=>['host'=>'t06-other']]],
            'topology'=>['private/topology.json','host_drift',['appRecovery'=>'control']],
            'keypair'=>['private/install.key','key_mismatch',['publicKeyB64'=>'invalid']],
        ] as $case=>[$file,$error,$changes]) {
            $path = "$root/$file";
            $bytes = file_get_contents($path);
            $this->refuse($case,$error,fn () => file_put_contents($path,json_encode(array_replace(json_decode($bytes,true),$changes))),
                fn () => file_put_contents($path,$bytes));
        }
        foreach (['private/verified/receipt.json','private/verified/manifest.json'] as $file) {
            $path = "$root/$file";
            $bytes = file_get_contents($path);
            $data = json_decode($bytes,true);
            $data['signatureB64'][0] = $data['signatureB64'][0] === 'a' ? 'b' : 'a';
            $this->refuse(basename($file),'invalid_signature',fn () => file_put_contents($path,json_encode($data)),
                fn () => file_put_contents($path,$bytes),\FlexCMS\Delivery\Trust\TrustException::class);
        }
        foreach (['private/staging'=>0500,'private/schema-intent.json'=>0644,'shared/secrets/app.key'=>0000] as $file=>$mode) {
            $path = "$root/$file";
            $old = fileperms($path) & 0777;
            $this->refuse('mode-'.basename($file),$mode === 0500 ? 'private_directory' : 'private_file',
                fn () => chmod($path,$mode),fn () => chmod($path,$old));
        }
        foreach ([
            'marker'=>['dlv_installations','account_id','foreign','foreign_marker'],
            'epoch'=>['dlv_installations','restore_epoch',str_repeat('1',64),'foreign_marker'],
            'stage'=>['dlv_installations','stage','validating','foreign_marker'],
            'receipt-digest'=>['dlv_receipts','receipt_digest',str_repeat('1',64),'foreign_marker'],
            'old-input'=>['dlv_steps','input_hash',str_repeat('1',64),'stale_step'],
            'result-hash'=>['dlv_steps','postcondition_digest',str_repeat('1',64),'step_digest'],
            'order'=>['dlv_steps','step','other.v1','step_order'],
            'revision'=>['corex_scope_routes','control_revision',2,'binding_conflict'],
            'role'=>['aut_role_matrix','scope','none','role_unavailable'],
            'admin'=>['sit_users','login_key','someone-else','admin_conflict'],
            'module'=>['mod_modules','edition','pro','module_inactive'],
            'site'=>['sit_sites','version',2,'site_conflict'],
            'history'=>['migrations','migration','unverified','schema_drift'],
        ] as $case=>[$table,$column,$value,$error]) {
            $db = $this->db($case === 'revision' ? 'control' : 'app');
            DisposableDatabaseGuard::fromEnvironment()->assertDisposable($db,$case === 'revision' ? 't06_control' : 't06_app');
            $query = $db->table($table);
            if ($table === 'dlv_steps') {
                $query->whereRaw("result_refs->>'subject' is not null");
            }
            if ($table === 'aut_role_matrix') {
                $query->where('action','panel');
            }
            if ($table === 'migrations') {
                $query->where('id',$db->table($table)->max('id'));
            }
            $old = $query->value($column);
            $this->refuse($case,$error,fn () => $query->update([$column=>$value]),function () use ($query,$column,$old,$db) {
                $query->update([$column=>$old]);
                $db->disconnect();
            });
        }
        $db = $this->db();
        DisposableDatabaseGuard::fromEnvironment()->assertDisposable($db,'t06_app');
        $query = $db->table('dlv_steps')->where('step','role.v1');
        $role = (array)$query->first();
        $this->refuse('failed','step_state',
            fn () => $query->update(['stage'=>'failed','result_refs'=>null,'postcondition_digest'=>null,'error_code'=>'incomplete']),
            function () use ($db,$query,$role) {
                $query->update($role);
                $db->disconnect();
            });
        $db = $this->db();
        DisposableDatabaseGuard::fromEnvironment()->assertDisposable($db,'t06_app');
        $query = $db->table('dlv_steps')->where('step','role.v1');
        $this->refuse('orphan-role','unowned_effect',fn () => $query->delete(),function () use ($db,$query,$role) {
            $query->insert($role);
            $db->disconnect();
        });
        $this->refuse('wrong-current','current_mismatch',function () use ($root) {
            symlink($root.'/shared',"$root/other");
            rename("$root/other","$root/current");
        }, function () use ($root) {
            symlink($this->state['verifiedTreePath'],"$root/other");
            rename("$root/other","$root/current");
        });
    }

    protected function tearDown(): void
    {
        if (isset($this->server)) {
            $this->server->stop();
        }
        if (isset($this->root)) {
            (new \Illuminate\Filesystem\Filesystem())->deleteDirectory($this->root);
        }
    }
}
