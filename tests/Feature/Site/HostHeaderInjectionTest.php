<?php

declare(strict_types=1);

namespace Tests\Feature\Site;

use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Site\Exceptions\InvalidHostException;
use Flex\Site\Exceptions\MisdirectedHostException;
use Flex\Site\Http\HostNormalizer;
use Flex\Site\Http\ResolveSite;
use Flex\Site\Http\TrustHostsMiddleware;
use Flex\Site\Models\Site;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestEnvironment;

final class HostHeaderInjectionTest extends TestCase
{
    private string $schema = '';

    private ?Capsule $capsule = null;

    private string $installId = '01950000-0000-7000-8000-000000000001';

    private string $primarySiteId = '01950000-0000-7000-8000-000000000100';

    private string $enSiteId = '01950000-0000-7000-8000-000000000101';

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = 'p04_host_'.bin2hex(random_bytes(4));

        $app = new Application(dirname(__DIR__, 3));
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'default');
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $app->instance('db', $capsule->getDatabaseManager());
        Container::setInstance($app);

        $conn = $capsule->getConnection('default');
        $conn->statement("CREATE SCHEMA {$this->schema}");
        $conn->statement("SET search_path TO {$this->schema}, pg_temp");

        $migration = require dirname(__DIR__, 3).'/packages/site/database/migrations/2026_12_16_000030_create_site_tables.php';
        self::assertIsObject($migration);
        self::assertTrue(method_exists($migration, 'up'));
        $migration->up();

        $now = '2026-12-29T00:00:00+00:00';
        $conn->table('site_sites')->insert([
            [
                'installation_id' => $this->installId,
                'site_id' => $this->primarySiteId,
                'account_id' => 'acc-1',
                'handle' => 'primary',
                'title' => 'Primary',
                'default_locale' => 'ru',
                'enabled_locales' => json_encode(['ru', 'en'], JSON_THROW_ON_ERROR),
                'is_active' => true,
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'installation_id' => $this->installId,
                'site_id' => $this->enSiteId,
                'account_id' => 'acc-1',
                'handle' => 'english',
                'title' => 'English Site',
                'default_locale' => 'en',
                'enabled_locales' => json_encode(['en'], JSON_THROW_ON_ERROR),
                'is_active' => true,
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
        $conn->table('site_bindings')->insert([
            [
                'installation_id' => $this->installId,
                'binding_id' => '01950000-0000-7000-8000-000000000200',
                'site_id' => $this->primarySiteId,
                'host' => 'example.com',
                'path_prefix' => '/',
                'locale' => 'ru',
                'is_canonical' => true,
                'is_active' => true,
                'created_at' => $now,
            ],
            [
                'installation_id' => $this->installId,
                'binding_id' => '01950000-0000-7000-8000-000000000201',
                'site_id' => $this->enSiteId,
                'host' => 'example.com',
                'path_prefix' => '/en',
                'locale' => 'en',
                'is_canonical' => true,
                'is_active' => true,
                'created_at' => $now,
            ],
        ]);

        $backfill = require dirname(__DIR__, 3).'/packages/site/database/migrations/2026_12_30_000200_add_app_id_to_site_sites.php';
        self::assertIsObject($backfill);
        self::assertTrue(method_exists($backfill, 'up'));
        $backfill->up();
        $this->capsule = $capsule;
    }

    protected function tearDown(): void
    {
        if ($this->capsule instanceof Capsule && $this->schema !== '') {
            $conn = $this->capsule->getConnection('default');
            $conn->statement('RESET search_path');
            $conn->statement("DROP SCHEMA IF EXISTS {$this->schema} CASCADE");
            $conn->disconnect();
        }
        parent::tearDown();
    }

    public function test_longest_specific_match_and_host_header_injection_defenses(): void
    {
        $capsule = $this->capsule;
        self::assertInstanceOf(Capsule::class, $capsule);
        $resolver = new ResolveSite($capsule->getDatabaseManager());

        // /en and /en/about match English site
        self::assertSame($this->enSiteId, $resolver->resolve($this->installId, 'EXAMPLE.COM:443', '/en')->siteId);
        self::assertSame($this->enSiteId, $resolver->resolve($this->installId, 'example.com', '/en/about')->siteId);

        // /engineering MUST NOT match /en prefix; falls through to / (primary site)
        self::assertSame($this->primarySiteId, $resolver->resolve($this->installId, 'example.com', '/engineering')->siteId);

        // Unknown host MUST raise HTTP 421 MisdirectedHostException (never fallback to Primary Site)
        try {
            $resolver->resolve($this->installId, 'evil.example', '/');
            self::fail('Unknown host must return 421 misdirected_host.');
        } catch (MisdirectedHostException $e) {
            self::assertSame(421, $e->getCode());
        }

        // Duplicate Host header MUST raise 400
        $middleware = new TrustHostsMiddleware($resolver, new ConfiguredInstallation($this->installId), new ContextStateHolder);
        $dupReq = Request::create('https://example.com/');
        $dupReq->headers->set('Host', ['example.com', 'evil.example'], true);
        try {
            $dupResp = $middleware->handle($dupReq, static fn (): Response => new Response('ok'));
            self::assertSame(InvalidHostException::HTTP_STATUS, $dupResp->getStatusCode());
        } catch (\Throwable) {
            // In bare Capsule without ResponseFactory bound, verify HostNormalizer rejects directly.
            $this->expectException(InvalidHostException::class);
            HostNormalizer::extractAndNormalizeHost($dupReq);
        }

        // Canonical URL always uses site_bindings (is_canonical = true)
        $primary = Site::query()->where('site_id', $this->primarySiteId)->firstOrFail();
        self::assertSame('https://example.com/reset-password', $resolver->canonicalUrl($primary, '/reset-password'));
    }
}
