<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use App\Bridge\Boot\ProfileServiceProvider;
use Dom\HTMLDocument;
use FlexCMS\Content\ContentServiceProvider;
use FlexCMS\Delivery\Bootstrap\Data\InstallLocation;
use FlexCMS\Delivery\Bootstrap\Setup;
use FlexCMS\Delivery\Installation\Fpm;
use FlexCMS\Delivery\Installation\Step;
use FlexCMS\Delivery\Schema\SchemaComposition;
use FlexCMS\Delivery\Trust\CanonicalJson;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\TestCase;
use Tests\Feature\Delivery\SignedInstallHost;

require_once dirname(__DIR__, 2).'/Feature/Delivery/SignedInstallHost.php';

final class SignedInstallJourneyTest extends TestCase
{
    use SignedInstallHost;

    public function test_signed_install_and_lost_response(): void
    {
        $this->start();
        $this->fresh('journey');
        $this->input['installationId'] = $id = (string) Str::uuid();
        $this->input['operationId'] = $operation = (string) Str::uuid();
        $root = $this->input['targetDir'];
        $store = $this->profile === 'store';
        self::assertSame(['.', '..', 'flex-setup.php', 'private'], scandir($root));
        $first = $this->setupCommand(true);
        self::assertFalse($first['autoloadLoadedBeforeHandoff']);
        self::assertSame([$root.'/flex-setup.php'], $first['includedFilesBeforeHandoff']);
        $this->bind();
        $tree = $first['verifiedTreePath'];
        $digest = hash_file('sha256', '/release/application.zip');
        self::assertSame($digest, $this->state['verified']['artifactDigest']);
        $planDigest = hash_file('sha256', '/release/plan.json');
        self::assertSame($planDigest, hash_file('sha256', "$tree/bootstrap/plan.json"));
        $map = json_decode(file_get_contents("$tree/profiles/schema-map.json"), true, flags: JSON_THROW_ON_ERROR);
        $modules = $map['profiles'][$this->profile]['schemaModules'];
        self::assertSame(SchemaComposition::CURRENT, array_map(fn ($module) => $module['version'], $modules));
        SchemaComposition::verifyFiles($modules, $tree);
        $app = $this->db();
        $control = $this->db('control');
        foreach (['app' => $app, 'control' => $control] as $name => $db) {
            self::assertSame(17, $db->scalar("select current_setting('server_version_num')::int / 10000"));
            self::assertSame($this->state[$name.'DbIdentity'], $db->scalar(
                "select system_identifier::text || '/' || current_database() || '#' || oid::text
                 from pg_control_system(), pg_database where datname=current_database()"));
            self::assertFalse($db->scalar("select has_schema_privilege('site_runtime','public','create')"));
        }
        $this->runStep('cluster', 'connection_identity');
        self::assertNull($app->scalar("select to_regclass('public.dlv_installations')"));
        $app->statement('grant create on schema public to site_runtime');
        try {
            $this->runStep('privileged', 'runtime_ddl');
            self::assertNull($app->scalar("select to_regclass('public.dlv_installations')"));
        } finally {
            $app->statement('revoke create on schema public from site_runtime');
        }
        if ($store) {
            $this->runStep('effect.storefront', 'interrupt');
            self::assertSame([1], array_column($this->trace, 'receipts'));
            self::assertSame(0, $app->table('cmz_stock_movements')->count());
            self::assertSame(0, $app->table('dlv_steps')->where('step', 'storefront.v1')->count());
            $this->assertSettled();
            $this->runStep('after.storefront', 'interrupt');
            self::assertSame(1, $app->table('cmz_stock_movements')->where('kind', 'receipt')->count());
        }
        $this->runStep('saved.publication', 'interrupt');
        self::assertSame(0, $app->table('pub_generations')->count());
        self::assertSame(0, $app->table('pub_heads')->count());
        $this->assertSettled();
        $this->runStep('before.probe', 'interrupt');
        self::assertSame('installing', $app->table('dlv_installations')->sole()->stage);
        self::assertSame(1, $app->table('pub_heads')->sole()->generation);
        self::assertSame([false], array_column($this->trace, 'ready'));
        self::assertSame([[
            ProfileServiceProvider::class, ContentServiceProvider::class, false,
        ]], array_column($this->trace, 'contentRegistration'));
        $this->assertSettled();
        $this->runStep('lose-lock', 'install_lock_lost');
        self::assertNull($app->table('dlv_installations')->sole()->active_release);
        self::assertFalse($app->table('dlv_steps')->where('step', 'ready.v1')->exists());
        $this->assertSettled();
        $done = $this->setupCommand(false);
        self::assertFalse($done['autoloadLoadedBeforeHandoff']);
        self::assertSame(['handed_off', $id, $operation, $tree],
            [$done['stage'], $done['installationId'], $done['operationId'], $done['verifiedTreePath']]);
        self::assertSame($tree, realpath("$root/current"));
        $marker = $app->table('dlv_installations')->sole();
        self::assertSame([$id, $this->profile, 'ready', 'b1'],
            [$marker->installation_id, $marker->profile, $marker->stage, $marker->active_release]);
        self::assertSame(1, $app->table('sit_users')->count());
        self::assertSame(1, $app->table('sit_sites')->count());
        self::assertSame(1, $app->table('aut_role_assignments')->count());
        self::assertSame(1, $app->table('pub_generations')->count());
        self::assertSame($store, $app->table('pg_tables')->where('schemaname', 'public')
            ->whereRaw("tablename ~ '^(cmz|str)_'")->exists());
        $steps = $app->table('dlv_steps')->orderBy('step')->get();
        self::assertCount(count(Step::cases()) + (int) $store, $steps);
        $this->bind();
        foreach ($steps as $step) {
            self::assertSame([$id, $operation, 'done', hash('sha256', $this->state['stage1CommitToken'].'/'.$step->step)],
                [$step->installation_id, $step->operation_id, $step->stage, $step->input_hash]);
            self::assertSame($step->postcondition_digest, CanonicalJson::digest(CanonicalJson::decodeStrict($step->result_refs)));
        }
        $node = $app->table('cms_revisions')->sole()->node_id;
        $location = new InstallLocation($root);
        Fpm::current($location, function (Fpm $fpm) use ($store, $node, $tree, $planDigest) {
            $this->http($fpm->request('/_environment'))->assertStatus(200)
                ->assertJsonPath('sapi', 'fpm-fcgi')->assertJsonPath('public', "$tree/public")
                ->assertJsonPath('plan', $planDigest);
            $this->http($fpm->request('/'))->assertStatus(200)->assertHeader('X-Release', $this->input['desiredRelease'])
                ->assertSee('Добро пожаловать');
            $this->http($fpm->request('/api/v1/page?path=%2F'))->assertStatus(200)
                ->assertJsonPath('generation', 'g1')->assertJsonPath('revision', 'r1')->assertJsonPath('pageId', $node);
            $this->http($fpm->request('/', [], 'foreign.invalid'))->assertStatus(404);
            $this->http($fpm->request('/install'))->assertStatus(403);
            if ($store) {
                $this->order($fpm);
            } else {
                $this->http($fpm->request('/api/v1/offers'))->assertStatus(404);
            }
        });
        $this->assertSettled();
        $saved = $this->postconditions();
        $this->input['appDb']['marker'] = 'other-volume';
        $this->setupCommand(false, 'intent_mismatch');
        self::assertSame($saved, $this->postconditions());
        $this->input['appDb']['marker'] = 'volume-app';
        $again = $this->setupCommand(false);
        self::assertSame([$id, $operation, $tree], [$again['installationId'], $again['operationId'], $again['verifiedTreePath']]);
        self::assertSame($saved, $this->postconditions());
        $this->assertSettled();
        $activations = $this->publisher->pdo()->query('select installation_id, intent_hash from pub_activations')->fetchAll();
        $intent = Setup::computePublisherIntentHash($this->state['intentHash'],
            $this->state['appDbIdentity'], $this->state['controlDbIdentity']);
        self::assertSame([['installation_id' => $id, 'intent_hash' => $intent]], $activations);
        fwrite(STDOUT, "J1 installationId=$id build=$digest openTickets=0\n");
    }

    private function http(array $response): TestResponse
    {
        [$status, $html, $headers] = $response;

        return TestResponse::fromBaseResponse(new Response($html, $status, $headers));
    }

    private function order(Fpm $fpm): void
    {
        $page = $this->http($fpm->request('/shop'))->assertStatus(200)->assertSee('data-available="true"', false);
        foreach (['carts', 'quantity', 'pickup', 'quotes', 'orders'] as $action) {
            $form = HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR)->querySelector('form');
            self::assertNotNull($form);
            $path = $form->getAttribute('action');
            self::assertStringEndsWith('/'.$action, $path);
            $pairs = [];
            foreach ($form->querySelectorAll('input') as $field) {
                $pairs[] = urlencode($field->getAttribute('name')).'='.urlencode($field->getAttribute('value'));
            }
            parse_str(implode('&', $pairs), $fields);
            self::assertNotEmpty($fields['_token']);
            if ($action === 'orders') {
                self::assertSame('129900', $fields['expectedTotal']['minor']);
                $fpm->request($path, $fields); // Discard the acknowledgment. Only the database can witness the commit.
                $before = $this->postconditions();
                $page = $this->http($fpm->request($path, $fields))->assertStatus(303)->assertHeader('Idempotent-Replayed', 'true');
                self::assertSame($before, $this->postconditions());
            } else {
                $page = $this->http($fpm->request($path, $fields))->assertStatus(200);
            }
        }
        $path = parse_url($page->headers->get('Location'), PHP_URL_PATH);
        $this->http($fpm->request($path))->assertStatus(200)->assertSee('Заказ принят')->assertSee('1 299,00 ₽');
    }

    private function postconditions(): array
    {
        $db = $this->db();
        $tables = ['sit_users', 'sit_sites', 'aut_role_assignments', 'dlv_installations', 'dlv_receipts',
            'dlv_steps', 'cms_revisions', 'pub_generations', 'pub_heads'];
        if ($this->profile === 'store') {
            self::assertSame(1, $db->table('cmz_orders')->count());
            self::assertSame([1], $db->table('cmz_stock_movements')->where('kind', 'receipt')->pluck('delta')->all());
            $stock = $db->table('cmz_stock_levels')->sole();
            self::assertSame(0, $stock->on_hand - $stock->reserved);
            array_push($tables, 'cmz_orders', 'cmz_stock_movements', 'cmz_stock_levels', 'str_cart_access');
        }
        $state = [];
        foreach ($tables as $table) {
            $state[$table] = $db->table($table)->get()->map(fn ($row) => hash('sha256', json_encode($row, JSON_THROW_ON_ERROR)))
                ->sort()->values()->all();
        }
        foreach (['private/install.key', 'shared/secrets/app.key', 'private/schema-intent.json'] as $path) {
            $state[$path] = hash_file('sha256', $this->input['targetDir'].'/'.$path);
        }

        return $state;
    }

    private function assertSettled(): void
    {
        self::assertSame(0, $this->db('control')->table('corex_scope_tickets')
            ->whereIn('state', ['outstanding', 'unknown', 'conflicting'])->count());
    }
}
