<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use Flex\Foundation\Recovery\Contracts\RestrictionOwner;
use Flex\Foundation\Recovery\Data\RecordedRestriction;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AssembledAppTestCase;

final class AssembledRecoveryOwnersTest extends AssembledAppTestCase
{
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
}
