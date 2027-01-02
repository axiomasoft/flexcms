<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use Flex\Foundation\Recovery\Contracts\RestrictionOwner;
use Flex\Foundation\Recovery\Data\RecordedRestriction;
use Flex\System\Recovery\Data\AuthenticatedCheckpoint;
use Flex\System\Recovery\Data\RestoredCheckpoint;
use Flex\System\Recovery\Data\RestrictionIntent;
use Flex\System\Recovery\Data\RestrictionReceipt;
use Flex\System\Recovery\ReconcileRecovery;
use Flex\System\Recovery\RecoveryException;
use Flex\System\Recovery\ReplayRestrictions;
use Flex\System\Recovery\RestrictionJournal;
use Flex\System\Recovery\RotateRestoreEpoch;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\AssembledAppTestCase;

final class AssembledRecoveryOwnersTest extends AssembledAppTestCase
{
    private string $journalDir = '';

    protected function tearDown(): void
    {
        if ($this->journalDir !== '') {
            (new Filesystem)->deleteDirectory($this->journalDir);
        }
        parent::tearDown();
    }

    public function test_replay_repairs_a_restored_use_without_trusting_an_advanced_cursor(): void
    {
        [$journal, $base, $intent] = $this->recordUseRevocation();
        $replay = $this->app->make(ReplayRestrictions::class);
        $pending = $journal->checkpoint($this->installationId);
        $operation = (string) Str::uuid7();

        $first = $replay->through(DB::connection(), self::restored($base), $pending, $journal, [], $operation);
        self::assertFalse($first->complete);
        self::assertSame(1, $first->ownerMutations);

        // A restored installation marker can cover the intent, but its owner row can be older.
        DB::table('cms_med_placements')->update(['revoked_at' => null]);
        $again = $replay->through(DB::connection(), self::restored($pending), $pending, $journal, [], $operation);
        self::assertFalse($again->complete);
        self::assertSame([$intent->changeId], $again->pendingIntents);
        self::assertSame(1, $again->ownerMutations);
        self::assertSame(1, DB::table('cms_med_placements')->whereNotNull('revoked_at')->count());

        $journal->confirm(new RestrictionReceipt(
            $this->installationId, $base->restoreEpoch, $intent->changeId, $this->siteId,
            'media', $intent->objectRef, 'revoke', $intent->position, gmdate('c'), hash('sha256', 'revoked'),
        ));
        $confirmed = $journal->checkpoint($this->installationId);
        $resume = $replay->through(DB::connection(), self::restored($pending), $confirmed, $journal, [], $operation);
        self::assertTrue($resume->complete);
        self::assertSame(0, $resume->ownerMutations);

        DB::table('cms_med_placements')->update(['revoked_at' => null]);
        foreach ([1, 0] as $mutations) {
            $result = $replay->through(DB::connection(), self::restored($confirmed), $confirmed, $journal, [], $operation);
            self::assertTrue($result->complete);
            self::assertSame($mutations, $result->ownerMutations);
            self::assertSame(1, DB::table('cms_med_placements')->whereNotNull('revoked_at')->count());
            self::assertSame(2, DB::table('sys_restrictions')->count());
        }
    }

    #[TestWith(['missing', 'checkpoint_missing'])]
    #[TestWith(['gap', 'restriction_gap'])]
    #[TestWith(['stale', 'checkpoint_mismatch'])]
    #[TestWith(['disabled', 'unknown_owner'])]
    #[TestWith(['marker', 'restriction_cursor_mismatch'])]
    #[TestWith(['restored', 'restriction_digest_mismatch'])]
    public function test_replay_checks_history_before_writing_even_at_the_tip(string $case, string $reason): void
    {
        [$journal] = $this->recordUseRevocation();
        $tip = $journal->checkpoint($this->installationId);
        DB::table('sys_installations')->update([
            'restriction_position' => $tip->position,
            'restriction_digest' => $case === 'marker' ? hash('sha256', 'wrong') : $tip->digest,
        ]);
        $restored = self::restored($tip, $case === 'restored' ? hash('sha256', 'wrong') : null);
        $replay = $case === 'disabled' ? new ReplayRestrictions : $this->app->make(ReplayRestrictions::class);
        if ($case === 'missing') {
            unlink($journal->installationDirectory($this->installationId).'/checkpoint.json');
        } elseif ($case === 'gap') {
            $journal->deleteRecordForNegativeTest($this->installationId, $tip->position);
        } elseif ($case === 'stale') {
            $journal->advanceEpoch($this->installationId, bin2hex(random_bytes(32)), $tip->position, $tip->digest);
        }

        try {
            $replay->through(DB::connection(), $restored, $tip, $journal, [], (string) Str::uuid7());
            self::fail('Unverifiable restrictions must keep recovery closed.');
        } catch (RecoveryException $failure) {
            self::assertSame($reason, $failure->reasonCode);
        }
        self::assertSame(0, DB::table('cms_med_placements')->whereNotNull('revoked_at')->count());
        self::assertSame(0, DB::table('sys_restrictions')->count());
    }

    public function test_replay_does_not_report_success_when_the_journal_moves_during_recovery(): void
    {
        [$journal, $base, $intent] = $this->recordUseRevocation();
        $journal->confirm(new RestrictionReceipt(
            $this->installationId, $base->restoreEpoch, $intent->changeId, $this->siteId,
            'media', $intent->objectRef, 'revoke', $intent->position, gmdate('c'), hash('sha256', 'revoked'),
        ));
        $tip = $journal->checkpoint($this->installationId);
        DB::listen(function (QueryExecuted $query) use ($journal, $tip): void {
            if (str_starts_with($query->sql, 'update "cms_med_placements"')) {
                $journal->advanceEpoch($this->installationId, bin2hex(random_bytes(32)), $tip->position, $tip->digest);
            }
        });

        try {
            $this->app->make(ReplayRestrictions::class)->through(
                DB::connection(), self::restored($base), $tip, $journal, [], (string) Str::uuid7(),
            );
            self::fail('A new checkpoint must be verified before reporting completion.');
        } catch (RecoveryException $failure) {
            self::assertSame('checkpoint_mismatch', $failure->reasonCode);
        }
        self::assertSame(1, DB::table('cms_med_placements')->whereNotNull('revoked_at')->count());
    }

    /** @return array{RestrictionJournal, AuthenticatedCheckpoint, RecordedRestriction} */
    private function recordUseRevocation(): array
    {
        foreach (['core/system/database/migrations/tenant', 'packages/media/database/migrations'] as $path) {
            self::assertSame(0, Artisan::call('migrate', ['--path' => $path, '--force' => true]), Artisan::output());
        }
        $this->journalDir = sys_get_temp_dir().'/flex-replay-'.Str::uuid7();
        $journal = new RestrictionJournal($this->journalDir, random_bytes(32));
        $base = $journal->seedBase($this->installationId, bin2hex(random_bytes(32)), 1, hash('sha256', 'base'));
        DB::table('sys_installations')->insert([
            'installation_id' => $this->installationId, 'edition' => 'cms', 'activation_id' => (string) Str::uuid7(),
            'deployment_id' => 'local', 'account_id' => $this->installationId, 'binding_id' => 'app',
            'binding_generation' => 1, 'account_incarnation' => 'a1', 'restore_epoch' => $base->restoreEpoch,
            'desired_release' => 'release', 'stage' => 'recovering', 'updated_at' => now(),
            'restriction_position' => $base->position, 'restriction_digest' => $base->digest,
        ]);
        $use = (string) Str::uuid7();
        DB::table('cms_med_placements')->insert([
            'id' => $use, 'installation_id' => $this->installationId, 'site_id' => $this->siteId,
            'file_id' => (string) Str::uuid7(), 'file_version' => 1, 'owner_kind' => 'page',
            'owner_id' => 'page-home', 'slot_key' => 'p1:1:ru:welcome:image', 'visibility' => 'public',
            'first_published_at' => now(), 'created_at' => now(),
        ]);
        $intent = $journal->begin(new RestrictionIntent(
            $this->installationId, $base->restoreEpoch, (string) Str::uuid7(), $this->siteId, 'media', 'use:'.$use, 'revoke', gmdate('c'),
        ));

        return [$journal, $base, $intent];
    }

    private static function restored(AuthenticatedCheckpoint $checkpoint, ?string $digest = null): RestoredCheckpoint
    {
        return new RestoredCheckpoint(
            true, 'verified', $checkpoint->installationId, 'release', 'base', hash('sha256', 'schema'),
            '0/1', '0/2', '0/3', '0/4', '0/3', 1, $checkpoint->position, $digest ?? $checkpoint->digest, 0, $checkpoint->restoreEpoch, 0, true,
        );
    }

    public function test_recovery_resolves_module_participants_and_refuses_duplicate_handlers_before_replay(): void
    {
        // Standalone constructor defaults contain no module owners. The assembled
        // coordinator must resolve both collaborators through their bindings.
        $this->app->make(ReconcileRecovery::class);
        self::assertTrue($this->app->resolved(RotateRestoreEpoch::class));
        self::assertTrue($this->app->resolved(ReplayRestrictions::class));

        $digest = hash('sha256', 'base');
        $epoch = bin2hex(random_bytes(32));
        $restored = new RestoredCheckpoint(
            true, 'verified', $this->installationId, 'release', 'base', $digest,
            '0/1', '0/2', '0/3', '0/4', '0/3', 1, 0, $digest, 0, $epoch, 0, true,
        );

        try {
            $this->app->make(ReplayRestrictions::class)->through(
                DB::connection(), $restored, new AuthenticatedCheckpoint($this->installationId, $epoch, 0, $digest, ''),
                new RestrictionJournal(sys_get_temp_dir().'/'.Str::uuid7(), random_bytes(32)),
                ['media' => static fn (): int => 0], (string) Str::uuid7(),
            );
            self::fail('A caller must never replace a registered owner.');
        } catch (RecoveryException $failure) {
            self::assertSame('invalid_owner', $failure->reasonCode);
        }
    }

    public function test_replay_revokes_only_the_target_installation_and_site_even_when_the_slot_is_reused(): void
    {
        self::assertSame(0, Artisan::call('migrate', ['--path' => 'packages/media/database/migrations', '--force' => true]), Artisan::output());
        $owners = [];
        foreach ($this->app->tagged(RestrictionOwner::class) as $owner) {
            self::assertInstanceOf(RestrictionOwner::class, $owner);
            self::assertArrayNotHasKey($owner->owner(), $owners);
            $owners[$owner->owner()] = $owner;
        }
        self::assertArrayHasKey('extensions', $owners);
        self::assertArrayHasKey('media', $owners);

        $file = (string) Str::uuid7();
        $use = (string) Str::uuid7();
        $other = (string) Str::uuid7();
        $connection = DB::connection();
        foreach ([
            [$this->installationId, $this->siteId, $use],
            [$this->installationId, $this->siteId, (string) Str::uuid7()],
            [$this->installationId, $other, (string) Str::uuid7()],
            [$other, $this->siteId, (string) Str::uuid7()],
        ] as [$installation, $site, $id]) {
            $connection->table('cms_med_placements')->insert([
                'id' => $id, 'installation_id' => $installation, 'site_id' => $site,
                'file_id' => $file, 'file_version' => 1, 'owner_kind' => 'page',
                'owner_id' => $id, 'slot_key' => $use, 'visibility' => 'public', 'created_at' => now(),
            ]);
        }

        $replay = fn (string $ref): int => $owners['media']->replay($connection, new RecordedRestriction(
            $this->installationId, 1, 0, '', 'intent', '', (string) Str::uuid7(),
            $this->siteId, 'media', $ref, 'revoke', '', '', '', '',
        ));
        self::assertSame(1, $replay('use:'.$use));
        self::assertSame(0, $replay('use:'.$use));
        self::assertSame(1, $replay('source:'.$file));
        self::assertSame(2, $connection->table('cms_med_placements')->whereNull('revoked_at')->count());
    }

    public function test_operator_recovery_and_release_commands_are_registered(): void
    {
        $commands = Artisan::all();
        self::assertArrayHasKey('flex:recovery:verify', $commands);
        self::assertArrayHasKey('flex:recovery:reconcile', $commands);
        self::assertArrayHasKey('flex:release:reconcile', $commands);
    }
}
