<?php

declare(strict_types=1);

namespace Tests\Feature\Sites;

use CoreX\Access\Roles\RoleAdministration;
use CoreX\Context\Exceptions\ScopeContextMismatch;
use CoreX\Context\Exceptions\ScopeStale;
use CoreX\Data\Exceptions\InvalidScopePayload;
use Dom\HTMLDocument;
use FlexCMS\Sites\Auth\SiteUserProvider;
use FlexCMS\Sites\NodeOperation;
use FlexCMS\Sites\Queue\PrepareSiteWork;
use FlexCMS\Sites\Queue\RunSiteWork;
use FlexCMS\Sites\Queue\SiteJobPayload;
use FlexCMS\Sites\Viewer;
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
        $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        foreach ($doc->getElementsByTagName('div') as $div) {
            if ($div->hasAttribute('wire:snapshot')) {
                return $div->getAttribute('wire:snapshot');
            }
        }
        self::fail('Livewire snapshot missing');
    }

    private function save(string $snapshot, string $title = 'applied')
    {
        return $this->postJson('https://a.test/'.ltrim(EndpointResolver::updatePath(), '/'), [
            'components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [
                ['path' => '', 'method' => 'save', 'params' => [$title]],
            ]]],
        ], ['X-Livewire' => 'true']);
    }

    public function test_invalid_livewire_title_does_not_block_epoch_change(): void
    {
        $snapshot = $this->livewireSnapshot();
        $before = $this->snapshot();
        $tickets = $this->localWrites();
        $this->save($snapshot, '<b>invalid</b>')->assertStatus(422)->assertExactJson(['error' => 'forbidden']);
        self::assertSame($before, $this->snapshot());
        self::assertSame($tickets, $this->localWrites());
        $this->changeEpoch();
    }

    public function test_livewire_commit_and_stale_version(): void
    {
        $snapshot = $this->livewireSnapshot();
        self::assertSame(['draft-a', 1, true], $this->record());
        $tickets = $this->localWrites();
        $this->save($snapshot)->assertOk()->assertSee('applied')->assertDontSee('draft-b');
        self::assertSame(['applied', 2, true], $this->record());
        $before = $this->snapshot();
        self::assertSame([...$tickets, 'committed'], $this->localWrites());
        $this->save($snapshot)->assertStatus(409)->assertExactJson(['error' => 'forbidden']);
        self::assertSame([...$tickets, 'committed', 'rolled-back'], $this->localWrites());
        self::assertSame($before, $this->snapshot());
        self::assertSame(['applied', 2, true], $this->record());
        $this->changeEpoch();
    }

    public function test_revoke_after_preview_denies_livewire_php_api_and_queue(): void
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
        $tickets = $this->localWrites();
        $this->get('https://a.test/admin')->assertForbidden()->assertExactJson(['error' => 'forbidden']);
        self::assertSame($before, $this->snapshot());
        $this->save($snapshot)->assertForbidden()->assertExactJson(['error' => 'forbidden']);
        $this->getJson('https://a.test/api/preview/'.self::NODE)->assertForbidden()->assertExactJson(['error' => 'forbidden']);
        $this->get('https://a.test/admin/nodes/'.self::NODE)->assertForbidden()->assertExactJson(['error' => 'forbidden']);
        $this->rejected(fn () => $this->staff(fn () => app(NodeOperation::class)->preview($this->a, app(Viewer::class), self::NODE)), 'forbidden');
        $this->rejected(fn () => $this->job(), 'forbidden');
        self::assertSame($tickets, $this->localWrites());
        $this->rejected(fn () => app('queue')->connection('sync')->push($job), 'forbidden');
        self::assertSame($before, $this->snapshot());
        self::assertSame(['draft-a', 1, false], $this->record());
        self::assertSame([...$tickets, 'rolled-back'], $this->localWrites());
        $this->rejected(fn () => app(RunSiteWork::class)->handle($job), 'forbidden');
        self::assertSame([...$tickets, 'rolled-back', 'rolled-back'], $this->localWrites());
        $this->changeEpoch();
        self::assertSame([...array_fill(0, 4, ['sites.http.denied', []]), ...array_fill(0, 2, ['sites.queue.denied', []])], $messages);
    }

    public function test_interrupted_intent_insert_rolls_back_with_its_ticket(): void
    {
        $before = $this->snapshot();
        $tickets = $this->localWrites();
        self::assertSame(0, DB::table('sit_work')->count());
        DB::listen(function ($event) use ($tickets) {
            if (str_starts_with($event->sql, 'insert into "sit_work"')) {
                self::assertSame(1, $event->connection->table('sit_work')->count());
                self::assertSame([...$tickets, 'outstanding'], $this->localWrites());
                throw new \DomainException('interrupt intent');
            }
        });
        try {
            $this->job();
            self::fail('Expected interrupt after insert');
        } catch (\DomainException $e) {
            self::assertSame('interrupt intent', $e->getMessage());
        }
        self::assertSame($before, $this->snapshot());
        self::assertSame([...$tickets, 'rolled-back'], $this->localWrites());
        $this->changeEpoch();
    }

    public function test_stored_proof_and_registered_queue(): void
    {
        $initial = $this->localWrites();
        $job = $this->job();
        self::assertSame([...$initial, 'committed'], $this->localWrites());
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
        $tickets = $this->localWrites();
        app('queue')->connection('sync')->push($job);
        self::assertSame(['job'], $writes);
        self::assertFalse(app()->bound(SiteJobPayload::class));
        self::assertSame(['saved', 2, true], $this->record());
        self::assertSame([...$tickets, 'committed'], $this->localWrites());
        $this->rejected(fn () => $runner->handle($job), 'conflict', 409);
        self::assertSame([...$tickets, 'committed', 'rolled-back'], $this->localWrites());
        $this->changeEpoch();
        self::assertSame(['saved', 2, true], $this->record());
    }

    public function test_epoch_change_stops_old_proof_and_session(): void
    {
        $job = $this->job();
        self::assertSame(['draft-a', 1, true], $this->record());
        $this->changeEpoch();
        $this->rejected(fn () => $this->staff(fn () => self::fail('stale callback')), 'stale');
        self::assertNull(app(SiteUserProvider::class)->retrieveById($this->editor->getAuthIdentifier()));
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
