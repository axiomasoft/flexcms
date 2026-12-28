<?php

declare(strict_types=1);

namespace Tests\Feature;

use Composer\Autoload\ClassLoader;
use CoreX\Access\Roles\RoleAdministration;
use CoreX\Context\Data\AccountRef;
use CoreX\Context\Data\TenantContext;
use CoreX\Context\Laravel\WorkAuthentication;
use CoreX\Invocation\Data\InvocationMetadata;
use CoreX\Operations\Invocation\Contracts\ClientRequestContext;
use CoreX\Operations\Invocation\Laravel\AuthenticatedOperationContext;
use FlexCMS\Delivery\Schema\DisposableDatabaseGuard;
use FlexCMS\Delivery\Schema\Exceptions\UnsafeDatabaseResetException;
use FlexCMS\Sites\Authorize;
use FlexCMS\Sites\Context\PublicAction;
use FlexCMS\Sites\Context\PublicExecution;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Feature\Concerns\ChannelParityChecks;
use Tests\Feature\Sites\SiteCase;
use Tests\Support\CoreXPointHandler;
use Tests\Support\DraftPatch;
use Tests\Support\ListPickupPoints;
use Tests\Support\PointList;
use Tests\Support\PointSelection;
use Tests\Support\PointTransport;
use Tests\Support\PublishedPointFixture;

require_once __DIR__.'/Sites/SiteCase.php';
require_once __DIR__.'/Concerns/ChannelParityChecks.php';
require_once __DIR__.'/../../packages/publication/tests/Support/PublishedPointFixture.php';

final class OperationParityTest extends SiteCase
{
    use ChannelParityChecks;

    private const array PAGES = [self::A => self::NODE, self::B => self::FOREIGN];

    private static ClassLoader $loader;

    private PublishedPointFixture $source;

    private ListPickupPoints $read;

    private Router $router;

    private array $facts;

    private array $errors;

    private array $deniedInput;

    private array $messages = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // The optional operations control is mounted from the same CoreX commit as the profile.
        self::$loader = new ClassLoader;
        self::$loader->addPsr4('Tests\\Support\\', __DIR__.'/../Support');
        if ($path = getenv('T12_COREX_OPERATIONS')) {
            self::$loader->addPsr4('CoreX\\Operations\\', $path);
        }
        self::$loader->register();
        self::assertTrue(class_exists(AuthenticatedOperationContext::class),
            'Set T12_COREX_OPERATIONS to the read-only packages/operations/src from the profile CoreX revision.');
    }

    public static function tearDownAfterClass(): void
    {
        self::$loader->unregister();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = new PublishedPointFixture($this->a->key(), $this->b->key());
        $this->read = new ListPickupPoints(app(Authorize::class), $this->source, self::PAGES);
        $this->router = app('router');
        app('events')->listen(MessageLogged::class, function (MessageLogged $event) {
            $this->messages[] = [$event->message, $event->context];
        });
        $root = __DIR__.'/../../contracts/fixtures/';
        $this->facts = json_decode(file_get_contents($root.'read/points-v1.json'), true, flags: JSON_THROW_ON_ERROR);
        $denied = json_decode(file_get_contents($root.'denied/points-v1.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['input', 'code', 'errors'], array_keys($denied));
        self::assertSame(['ids' => 'info1', 'internal' => true], $denied['input']);
        self::assertSame('invalid_input', $denied['code']);
        $this->deniedInput = $denied['input'];
        $this->errors = $denied['errors'];
        self::assertSame(['generation', 'input', 's1', 's2'], array_keys($this->facts));
        self::assertSame(['g41', ['ids' => 'info1']], [$this->facts['generation'], $this->facts['input']]);
        self::assertSame(['authentication_required' => 401, 'forbidden' => 403, 'hidden' => 404,
            'conflict' => 409, 'invalid_input' => 422, 'unavailable' => 503], $this->errors);
    }

    private function register(): void
    {
        (new PointTransport($this->read, self::PAGES))->register($this->router);
    }

    private function local(SiteScope $scope, array $input): PointList
    {
        $guest = Viewer::guest();

        return app(PublicExecution::class)->run($scope, $guest, PublicAction::Read, function () use ($scope, $guest, $input) {
            self::assertNull(auth()->user());
            self::assertNull($guest->subject());
            self::assertFalse(app()->bound('sites.data'));

            return $this->read->handle($scope, $guest, PointSelection::validated($input));
        });
    }

    private function requestFor(string $path, string $host = 'a', ?string $client = 'editor-client', ?array $patch = null): Request
    {
        $request = Request::create("https://$host.test/$path", $patch === null ? 'GET' : 'PATCH', $patch ?? []);
        if ($client !== null) {
            $request->attributes->set('corex.client_id', $client);
        }

        return $request;
    }

    private function send(Request $request): Response
    {
        $outer = request();
        $route = app()->bound(Route::class) ? app(Route::class) : null;
        app()->instance('request', $request);
        try {
            $response = (clone $this->router)->dispatch($request);
            $this->clean($response->getContent());

            return $response;
        } finally {
            app()->instance('request', $outer);
            app()->forgetInstance(Route::class);
            if ($route !== null) {
                app()->instance(Route::class, $route);
            }
        }
    }

    private function core(array $input, array $parameters = []): array
    {
        $request = $this->requestFor('staff/points');
        $context = PointTransport::context($request, new InvocationMetadata('probe', 'v1', 'points.read', 'GET'));

        return (new CoreXPointHandler($request, $this->read, self::PAGES))->handle($context, $input, $parameters);
    }

    private function state(): array
    {
        return [
            'sites' => $this->snapshot(), 'user' => auth()->user()?->getAuthIdentifier(),
            'request' => request()->getUri(), 'selections' => $this->source->selections,
            'closed' => $this->source->closedReads, 'tickets' => $this->localWrites(),
            'template' => hash_file('sha256', __DIR__.'/../Support/points.blade.php'),
        ];
    }

    private function problem(
        Request $request,
        string $code,
        bool $rollback = false,
        ?string $site = self::A,
        ?string $coreReason = null,
    ): void {
        $before = $this->state();
        $status = $this->errors[$code];
        $operation = match ($request->getPathInfo()) {
            '/points' => 'public', '/cards' => 'blade', '/staff/points' => 'points.read', '/staff/draft' => 'draft.patch',
        };
        if ($coreReason !== null) {
            $context = PointTransport::context($request, new InvocationMetadata('probe', 'v1', $operation, $request->method()));
            $handler = new CoreXPointHandler($request, $this->read, self::PAGES);
            $this->rejected(fn () => $handler->handle($context, $request->all(), []), $coreReason, $status);
            self::assertSame($before, $this->state());
            $forwarded = $request->headers->has('X-Forwarded-Host') ? ' forwarded' : '';
            fwrite(STDOUT, " CoreX $operation {$request->getHost()}$forwarded $status $coreReason\n");
        }
        $response = $this->send($request);
        self::assertSame($status, $response->getStatusCode(), $request->getPathInfo());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue(Str::isUuid($body['requestId']));
        self::assertSame(['type' => 'urn:points:'.$code, 'title' => Response::$statusTexts[$status],
            'status' => $status, 'code' => $code, 'requestId' => $body['requestId']], $body);
        $last = $this->messages[array_key_last($this->messages)];
        self::assertSame(['points.denied', ['operation' => $operation, 'site' => $status === 401 ? null : $site,
            'version' => 'v1', 'reason' => $code, 'requestId' => $body['requestId']]], $last);
        if ($rollback) {
            $before['tickets'][] = 'rolled-back';
        }
        self::assertSame($before, $this->state());
        fwrite(STDOUT, " {$request->getPathInfo()} $status $code sites=".hash('sha256', serialize($before['sites']))
            .' tickets='.json_encode(array_count_values($before['tickets']))."\n");
    }

    private function clean(string $raw): void
    {
        $secret = PublishedPointFixture::CANARY;
        foreach ([$secret, htmlspecialchars($secret), rawurlencode($secret), base64_encode($secret),
            trim(json_encode($secret, JSON_HEX_AMP | JSON_THROW_ON_ERROR), '"')] as $value) {
            self::assertStringNotContainsString($value, $raw);
        }
        self::assertStringNotContainsString('internal', $raw);
    }

    protected function tearDown(): void
    {
        try {
            $this->clean(serialize($this->messages));
            self::assertSame(0, $this->source->closedReads);
        } finally {
            parent::tearDown();
        }
    }

    public function test_guest_and_expired_context(): void
    {
        $this->register();
        $input = $this->facts['input'];
        $patch = ['version' => 1, 'title' => 'guest'];
        $request = $this->requestFor('staff/points?ids=info1');
        $context = PointTransport::context($request, new InvocationMetadata('before', 'v1', 'points.read', 'GET'));
        $handler = new CoreXPointHandler($request, $this->read, self::PAGES);
        $tickets = $this->localWrites();
        self::assertNull($handler->resolvedSite());
        self::assertSame($this->facts['s1'], $handler->handle($context, $input, []));
        self::assertSame(self::A, $handler->resolvedSite()?->siteId);
        app(WorkAuthentication::class)->run(null, function () use ($handler, $context, $input, $patch) {
            self::assertSame($this->facts['s1'], (array) $this->local($this->a, $input));
            $before = $this->state();
            $this->problem($this->requestFor('staff/points?ids=info1'), 'authentication_required');
            $this->problem($this->requestFor('staff/draft', patch: $patch + ['principal' => self::ADMIN]), 'authentication_required');
            $this->rejected(fn () => $handler->handle($context, $input, []), 'forbidden');
            self::assertNull($handler->resolvedSite());
            $this->rejected(fn () => app(PublicExecution::class)->run($this->a, Viewer::guest(), PublicAction::Read,
                fn () => DraftPatch::validated($patch)->apply($this->a, app(Viewer::class), self::NODE)), 'forbidden');
            self::assertSame($before, $this->state());
        });

        $writer = DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        $version = static fn ($db) => $db->table('sit_users')->where('subject_id', self::EDITOR)->value('version');
        self::assertSame(1, $version(DB::connection()));
        config(['database.connections.observer' => config('database.connections.pgsql')]);
        DB::transaction(function () use ($version, $writer) {
            self::assertSame(1, DB::table('sit_users')->where('subject_id', self::EDITOR)->increment('version'));
            self::assertSame(2, $version(DB::connection()));
            $observer = DB::connection('observer');
            $pid = $observer->selectOne('SELECT pg_backend_pid() AS pid')->pid;
            self::assertNotSame($writer, $pid);
            self::assertSame(1, $version($observer));
            fwrite(STDOUT, " revoke writer=$writer reader=$pid before=1 dirty=2\n");
        });
        DB::purge('pgsql');
        $reader = DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertNotSame($writer, $reader);
        self::assertSame(2, $version(DB::connection()));
        fwrite(STDOUT, " revoke committed reader=$reader version=2\n");
        $before = $this->state();
        $this->rejected(fn () => $handler->handle($context, $input, []), 'membership');
        $this->problem($this->requestFor('staff/points?ids=info1&internal=true'), 'forbidden', coreReason: 'membership');
        $this->problem($this->requestFor('staff/draft?extra=1', patch: $patch), 'forbidden', coreReason: 'membership');
        $this->problem($request, 'forbidden');
        $this->problem($this->requestFor('staff/draft', patch: $patch), 'forbidden');
        self::assertSame($before, $this->state());
        self::assertSame($this->facts['s1'], (array) $this->local($this->a, $input));
        self::assertSame($tickets, $this->localWrites());
        $this->changeEpoch();
    }

    public function test_revoked_role_cannot_read_or_patch(): void
    {
        $this->register();
        $input = $this->facts['input'];
        self::assertSame($this->facts['s1'], $this->core($input));
        $assigned = fn () => DB::table('aut_role_assignments')->where('role_id', $this->role)
            ->where('principal_id', self::EDITOR)->exists();
        $writer = DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertTrue($assigned());
        DB::transaction(function () use ($assigned) {
            app(RoleAdministration::class)->unassign($this->role, $this->editor);
            self::assertFalse($assigned());
        });
        DB::purge('pgsql');
        $reader = DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertNotSame($writer, $reader);
        self::assertFalse($assigned());
        fwrite(STDOUT, " role revoked writer=$writer reader=$reader assigned=".(int) $assigned()."\n");
        $before = $this->state();
        $this->rejected(fn () => $this->core($input), 'forbidden');
        $this->problem($this->requestFor('staff/points?ids=info1'), 'forbidden');
        self::assertSame($before, $this->state());
        $this->problem($this->requestFor('staff/draft', patch: ['version' => 1, 'title' => 'next']), 'forbidden', true);
        self::assertSame($this->facts['s1'], (array) $this->local($this->a, $input));
        $this->changeEpoch();
    }

    public function test_staff_access_precedes_wire_validation(): void
    {
        $this->register();
        $patch = ['version' => 1, 'title' => 'ok'];
        foreach (['staff/points?ids=info1&internal=true' => null, 'staff/draft?extra=1' => $patch] as $path => $body) {
            $this->problem($this->requestFor($path, client: 'other', patch: $body),
                'authentication_required', coreReason: 'authentication_required');
            $this->problem($this->requestFor($path, 'b', patch: $body), 'forbidden', site: self::B, coreReason: 'membership');
            $this->problem($this->requestFor($path, 'unknown', patch: $body), 'hidden', site: null, coreReason: 'domain');
            $forwarded = $this->requestFor($path, patch: $body);
            $forwarded->headers->set('X-Forwarded-Host', 'b.test');
            $this->problem($forwarded, 'hidden', site: null, coreReason: 'domain');
        }
        $get = Request::create('https://a.test/staff/points?ids=info1', content: '{"siteId":"s2"}');
        $get->attributes->set('corex.client_id', 'other');
        $this->problem($get, 'authentication_required', coreReason: 'authentication_required');
        $get->attributes->set('corex.client_id', 'editor-client');
        $this->problem($get, 'invalid_input', coreReason: 'invalid_input');
        $this->problem($this->requestFor('staff/points?%20ids=info1'), 'invalid_input', coreReason: 'invalid_input');
        $this->problem($this->requestFor('staff/points?ids=info1&ids=info2'), 'invalid_input', coreReason: 'invalid_input');
        $this->changeEpoch();
    }

    public function test_scope_and_input_are_separate(): void
    {
        $this->register();
        $before = $this->state();
        $input = $this->facts['input'];
        $this->problem($this->requestFor('points?ids=info1', 'unknown'), 'hidden', site: null);
        $this->problem($this->requestFor('staff/points?ids=info1', 'b'), 'forbidden', site: self::B);
        $this->problem($this->requestFor('points?ids=info1&ids=info2'), 'invalid_input');
        $this->problem($this->requestFor('staff/draft?title=override', patch: ['version' => 1, 'title' => 'ok']),
            'invalid_input', coreReason: 'invalid_input');
        $this->problem(Request::create('https://a.test/points?ids=info1', content: '{"siteId":"s2"}'), 'invalid_input');
        $this->rejected(fn () => app(PublicExecution::class)->run($this->a, Viewer::guest(), PublicAction::Read,
            fn () => $this->read->handle($this->b, app(Viewer::class), PointSelection::validated($input))), 'hidden', 404);
        foreach (['siteId' => self::B, 'account' => self::ACCOUNT, 'role' => 'admin', 'principal' => self::ADMIN,
            'client' => 'editor-client', 'scope' => 's2', 'internal' => PublishedPointFixture::CANARY] as $key => $value) {
            $this->rejected(fn () => $this->core($input + [$key => $value]), 'invalid_input', 422);
            $patch = ['version' => 1, 'title' => 'new', $key => $value];
            $this->problem($this->requestFor('staff/draft', patch: $patch), 'invalid_input');
        }
        foreach (['', ['info1'], 'info1,,other', implode(',', array_fill(0, 25, 'info1'))] as $ids) {
            $this->rejected(fn () => $this->local($this->a, ['ids' => $ids]), 'invalid_input', 422);
        }
        self::assertSame(['ids' => ['b', 'info1']], (array) PointSelection::validated(['ids' => 'b,info1,b']));
        foreach ([['version' => '1', 'title' => 'ok'], ['version' => 0, 'title' => 'ok'], ['version' => 1, 'title' => '<bad>']] as $patch) {
            $this->problem($this->requestFor('staff/draft', patch: $patch), 'invalid_input');
        }
        $this->rejected(fn () => DraftPatch::validated(['version' => 1, 'title' => 'ok'], ['site' => 's2']), 'invalid_input', 422);
        self::assertSame($before, $this->state());
        $this->changeEpoch();
    }

    public function test_context_substitution(): void
    {
        $before = $this->state();
        $request = $this->requestFor('staff/points?ids=info1');
        $handler = new CoreXPointHandler($request, $this->read, self::PAGES);
        $meta = new InvocationMetadata('probe', 'v1', 'points.read', 'GET');
        $admin = app(WorkAuthentication::class)->run($this->admin, fn () => PointTransport::context($request, $meta));
        $this->rejected(fn () => $handler->handle($admin, $this->facts['input'], []), 'forbidden');
        $foreign = $this->createStub(ClientRequestContext::class);
        $foreign->method('tenant')->willReturn(new TenantContext(new AccountRef(self::OTHER, 'other', 'active', [], [])));
        $foreign->method('principal')->willReturn($this->editor);
        $foreign->method('metadata')->willReturn($meta);
        $foreign->method('clientId')->willReturn('editor-client');
        $this->rejected(fn () => $handler->handle($foreign, $this->facts['input'], []), 'forbidden');
        foreach ([['v2', 'points.read', 'GET'], ['v1', 'draft.patch', 'GET'], ['v1', 'points.read', 'PATCH']] as $parts) {
            $context = PointTransport::context($request, new InvocationMetadata('probe', ...$parts));
            $this->rejected(fn () => $handler->handle($context, $this->facts['input'], []), 'forbidden');
        }
        self::assertSame($before, $this->state());
        $this->changeEpoch();
    }

    public function test_snapshot_and_disposable_guard(): void
    {
        $before = $this->state();
        foreach (['pgsql', 'control'] as $name) {
            $db = DB::connection($name);
            $guard = new DisposableDatabaseGuard('testing', '', [$db->getDatabaseName()]);
            try {
                $guard->resetPublicSchema($db, $db->getDatabaseName());
                self::fail('Reset without marker');
            } catch (UnsafeDatabaseResetException $failure) {
                self::assertSame('disposable_guard_marker', $failure->errorCode);
            }
            self::assertSame($before, $this->state());
        }
        $trap = new PublishedPointFixture($this->a->key(), $this->b->key());
        try {
            $trap->read($this->a, ['info1'], ['id', 'title', 'address', 'internal']);
            self::fail('Closed column accepted');
        } catch (\LogicException $error) {
            self::assertSame('closed_column', $error->getMessage());
            self::assertSame(1, $trap->closedReads);
        }
        self::assertSame($before, $this->state());
        $this->rejected(fn () => $this->source->read($this->a, ['info1'], ['id', 'address', 'title']), 'invalid_input', 422);
        self::assertSame($before, $this->state());
        $foreign = new PublishedPointFixture($this->b->key(), $this->b->key());
        $this->rejected(fn () => $foreign->read($this->a, ['info1'], ['id', 'title', 'address']), 'hidden', 404);
        self::assertSame([], $foreign->selections);
        $this->source = new PublishedPointFixture($this->a->key(), $this->b->key(), '');
        $this->read = new ListPickupPoints(app(Authorize::class), $this->source, self::PAGES);
        $this->register();
        $this->rejected(fn () => $this->local($this->a, $this->facts['input']), 'unavailable', 503);
        $this->problem($this->requestFor('points?ids=info1'), 'unavailable');
        self::assertSame($before, $this->state());
        $this->changeEpoch();
    }

    public function test_blade_failure_does_not_read_closed_data(): void
    {
        $this->register();
        $before = $this->state();
        $frame = null;
        view()->composer('*', function ($view) use (&$frame) {
            $frame = [app(SiteScope::class)->siteId, auth()->user(), app(Viewer::class)->subject(),
                (array) $view->getData()['points']];
            throw new Denied('unavailable', 503);
        });
        $failed = $this->send($this->requestFor('cards?ids=info1', 'b', null));
        self::assertSame([self::B, null, null, $this->facts['s2']], $frame);
        self::assertSame(503, $failed->getStatusCode());
        self::assertSame('unavailable', json_decode($failed->getContent(), true, flags: JSON_THROW_ON_ERROR)['code']);
        $before['selections'][] = [self::B, 'g41', ['info1'], ['id', 'title', 'address']];
        self::assertSame($before, $this->state());
        self::assertSame($this->facts['s1'], (array) $this->local($this->a, $this->facts['input']));
        $this->changeEpoch();
    }

    public function test_unregister_transport_keeps_local_read(): void
    {
        $local = $this->local($this->a, $this->facts['input']);
        $routes = clone $this->router->getRoutes();
        $keys = fn () => array_map(static fn (Route $route) => [$route->methods(), $route->uri()],
            $this->router->getRoutes()->getRoutes());
        $before = $keys();
        $this->register();
        $dirty = $keys();
        self::assertNotSame($before, $dirty);
        self::assertSame([...$before, [['GET', 'HEAD'], 'points'], [['GET', 'HEAD'], 'cards'],
            [['GET', 'HEAD'], 'staff/points'], [['PATCH'], 'staff/draft']], $dirty);
        self::assertSame(200, $this->send($this->requestFor('points?ids=info1'))->getStatusCode());
        $this->router->setRoutes($routes);
        self::assertSame($before, $keys());
        $state = $this->state();
        foreach (['points', 'cards', 'staff/points', 'staff/draft'] as $path) {
            try {
                $this->send($this->requestFor($path, patch: $path === 'staff/draft' ? [] : null));
                self::fail('Transport still registered');
            } catch (NotFoundHttpException $error) {
                self::assertSame(404, $error->getStatusCode());
            }
            self::assertSame($state, $this->state());
        }
        self::assertEquals($local, $this->local($this->a, $this->facts['input']));
        fwrite(STDOUT, ' routes='.count($before).'->'.count($dirty).'->'.count($keys())." removed=404 local=info1\n");
        $this->changeEpoch();
    }
}
