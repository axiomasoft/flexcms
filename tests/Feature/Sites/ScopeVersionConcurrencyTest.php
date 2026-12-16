<?php

declare(strict_types=1);

namespace Tests\Feature\Sites;

use CoreX\Access\Roles\RoleAdministration;
use CoreX\Context\Contracts\{PhysicalBindingVerifier, TenantContextResolver};
use CoreX\Context\Data\PhysicalBinding;
use CoreX\Context\Exceptions\{ScopeContextMismatch, ScopeStale};
use CoreX\Context\Laravel\DatabaseScopeControl;
use CoreX\Data\Exceptions\InvalidScopePayload;
use FlexCMS\Sites\{NodeOperation, Viewer};
use FlexCMS\Sites\Queue\{PrepareSiteWork, RunSiteWork, SiteJobPayload};
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;

require_once __DIR__.'/SiteCase.php';

final class ScopeVersionConcurrencyTest extends SiteCase
{
    private function job(): SiteJobPayload
    {
        return $this->staff(fn () => app(PrepareSiteWork::class)->handle($this->a, app(Viewer::class), self::NODE, 1, 'saved'));
    }

    private function record(): array
    {
        DB::purge('observer');
        config(['database.connections.observer' => config('database.connections.pgsql')]);
        $db = DB::connection('observer');
        $pid = $db->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertNotSame(DB::selectOne('SELECT pg_backend_pid() AS pid')->pid, $pid);
        $node = $db->table('sit_nodes')->where('id', self::NODE)->first(['title', 'version']);
        $role = $db->table('aut_role_assignments')->where('principal_id', self::EDITOR)->exists();
        fwrite(STDOUT, " reader=$pid version=$node->version assigned=".(int) $role."\n");
        return [$node->title, $node->version, $role];
    }

    private function livewireSnapshot(): string
    {
        $this->sessionAs($this->editor);
        $html = $this->get('https://a.test/admin/nodes/'.self::NODE)
            ->assertOk()->assertSee('draft-a')->assertSee('Сохранить')->assertDontSee('draft-b')->getContent();
        $doc = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        foreach ($doc->getElementsByTagName('div') as $div) {
            if ($div->hasAttribute('wire:snapshot')) {
                return $div->getAttribute('wire:snapshot');
            }
        }
        self::fail('Livewire snapshot missing');
    }

    private function save(string $snapshot)
    {
        return $this->postJson('https://a.test/'.ltrim(EndpointResolver::updatePath(), '/'), [
            'components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [
                ['path' => '', 'method' => 'save', 'params' => ['applied']],
            ]]],
        ], ['X-Livewire' => 'true']);
    }

    public function testLivewireCommitAndStaleVersion(): void
    {
        $snapshot = $this->livewireSnapshot();
        self::assertSame(['draft-a', 1, true], $this->record());
        $this->save($snapshot)->assertOk()->assertSee('applied')->assertDontSee('draft-b');
        self::assertSame(['applied', 2, true], $this->record());
        $before = $this->snapshot();
        $this->save($snapshot)->assertStatus(409);
        self::assertSame($before, $this->snapshot());
        self::assertSame(['applied', 2, true], $this->record());
    }

    public function testRevokeAfterPreviewDeniesLivewirePhpApiAndQueue(): void
    {
        $messages = [];
        app('events')->listen(MessageLogged::class, static function ($event) use (&$messages) {
            $messages[] = [$event->message, $event->context];
        });
        $job = $this->job();
        $snapshot = $this->livewireSnapshot();
        self::assertSame(['draft-a', 1, true], $this->record());
        $pid = DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        config(['database.connections.revoker' => config('database.connections.pgsql')]);
        DB::setDefaultConnection('revoker');
        try {
            $other = DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
            self::assertNotSame($pid, $other);
            app(RoleAdministration::class)->unassign($this->role, $this->editor);
            fwrite(STDOUT, " preview=$pid revoke=$other\n");
        } finally {
            DB::setDefaultConnection('pgsql');
        }
        self::assertSame(['draft-a', 1, false], $this->record());
        $before = $this->snapshot();
        $this->save($snapshot)->assertForbidden()->assertExactJson(['error' => 'forbidden']);
        $this->getJson('https://a.test/api/preview/'.self::NODE)->assertForbidden()->assertExactJson(['error' => 'forbidden']);
        $this->get('https://a.test/admin/nodes/'.self::NODE)->assertForbidden()->assertExactJson(['error' => 'forbidden']);
        $this->rejected(fn () => $this->staff(fn () => app(NodeOperation::class)->preview($this->a, app(Viewer::class), self::NODE)), 'forbidden');
        $this->rejected(fn () => $this->job(), 'forbidden');
        $this->rejected(fn () => app('queue')->connection('sync')->push($job), 'forbidden');
        self::assertSame($before, $this->snapshot());
        self::assertSame(['draft-a', 1, false], $this->record());
        self::assertSame([['sites.http.denied', []], ['sites.http.denied', []], ['sites.http.denied', []], ['sites.queue.denied', []]], $messages);
    }

    public function testStoredProofAndRegisteredQueue(): void
    {
        $job = $this->job();
        self::assertSame(['site', 'reference', 'scope', 'seal'], array_keys((array) $job));
        self::assertSame(['version', 'deployment_id', 'account_id', 'workspace_id', 'binding_id', 'binding_generation',
            'account_incarnation', 'restore_epoch', 'principal_kind', 'principal_id'], array_keys($job->scope));
        self::assertSame(3, $job->scope['version']);
        self::assertStringNotContainsString('saved', serialize($job));
        $runner = app(RunSiteWork::class);
        $this->rejected(fn () => $runner->handle(new SiteJobPayload($this->b->key(), $job->reference, $job->scope, $job->seal)), 'job');
        $service = ['principal_kind' => 'service'] + $job->scope;
        $this->rejected(fn () => $runner->handle(new SiteJobPayload($job->site, $job->reference, $service, $job->seal)), 'job');
        $before = $this->snapshot();
        try {
            $runner->handle(new SiteJobPayload($job->site, $job->reference, $job->scope + ['extra' => 1], $job->seal));
            self::fail('extra');
        } catch (InvalidScopePayload $exception) {
            self::assertSame('Data scope payload key [scope] is missing or malformed.', $exception->getMessage());
        }
        self::assertSame($before, $this->snapshot());
        try {
            $runner->handle(new SiteJobPayload($job->site, $job->reference, $job->scope, str_repeat('0', 64)));
            self::fail('proof');
        } catch (ScopeContextMismatch $exception) {
            self::assertSame('Unverified stored work provenance.', $exception->getMessage());
        }
        self::assertSame($before, $this->snapshot());
        self::assertSame(['draft-a', 1, true], $this->record());
        auth()->guard()->forgetUser();
        $writes = [];
        DB::listen(static function ($event) use (&$writes) {
            if (str_starts_with($event->sql, 'update "sit_nodes"')) {
                $writes[] = app(Viewer::class)->kind()->value;
            }
        });
        app('queue')->connection('sync')->push($job);
        self::assertSame(['job'], $writes);
        self::assertFalse(app()->bound(SiteJobPayload::class));
        self::assertSame(['saved', 2, true], $this->record());
        $this->rejected(fn () => $runner->handle($job), 'conflict', 409);
        self::assertSame(['saved', 2, true], $this->record());
    }

    public function testEpochChangeStopsOldProofAndSession(): void
    {
        $job = $this->job();
        $control = app(DatabaseScopeControl::class);
        $initial = DB::connection('control')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertSame(['draft-a', 1, true], $this->record());
        DB::purge('control');
        $writer = DB::connection('control')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertNotSame($initial, $writer);
        $revision = $control->drain(self::ACCOUNT, $control->close(self::ACCOUNT, 1));
        $this->rejected(fn () => $this->site('a'), 'closed');
        $binding = new PhysicalBinding('t03', 'primary', 1, 'first', bin2hex(random_bytes(32)));
        DB::connection('observer')->table('dlv_installations')->update(['restore_epoch' => $binding->restoreEpoch]);
        $verify = function (PhysicalBinding $next): bool {
            app(PhysicalBindingVerifier::class)->verify($next, app(TenantContextResolver::class)->current(), DB::connection());
            return true;
        };
        $before = $this->snapshot();
        try {
            $control->reopen(self::ACCOUNT, $revision, $this->a->physical, $verify);
            self::fail('rollback');
        } catch (ScopeContextMismatch $e) {
            self::assertSame('A verified new binding fence is required.', $e->getMessage());
        }
        self::assertSame($before, $this->snapshot());
        $control->reopen(self::ACCOUNT, $revision, $binding, $verify);
        DB::purge('control');
        $reader = DB::connection('control')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertNotSame($writer, $reader);
        fwrite(STDOUT, " epoch control before=$initial writer=$writer reader=$reader\n");
        self::assertSame($binding->restoreEpoch, $this->site('a')->physical->restoreEpoch);
        $this->rejected(fn () => $this->staff(fn () => self::fail('stale callback')), 'stale');
        self::assertNull(app(\FlexCMS\Sites\Auth\SiteUserProvider::class)->retrieveById($this->editor->getAuthIdentifier()));
        $before = $this->snapshot();
        try {
            app(RunSiteWork::class)->handle($job);
            self::fail('old proof');
        } catch (ScopeStale $failure) {
            self::assertSame('Work belongs to a stale physical binding.', $failure->getMessage());
        }
        self::assertSame($before, $this->snapshot());
        self::assertSame(['draft-a', 1, true], $this->record());
    }
}
