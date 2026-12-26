<?php

declare(strict_types=1);

namespace FlexCMS\Extensions;

use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;

final class RequestInstall
{
    /** The signed server confirmation pins purchase, version, scope and initiating member. */
    public function handle(SiteScope $site, Viewer $viewer, array $input): string
    {
        return Access::write($site, $viewer, 'install', function ($release) use ($site, $input) {
            $row = self::intent($site, $input, 'install', $release);
            $inserted = DB::table('ext_requests')->insertOrIgnore($row);
            if (! $inserted) {
                self::replay($row);

                return $input['operation'];
            }
            Catalog::confirm($site, (object) $row, $release);

            return $input['operation'];
        });
    }

    public static function intent(SiteScope $site, array $input, string $action, string $release): array
    {
        $user = auth()->user();
        if ($input['identity'] !== $user->getAuthIdentifier() || $input['action'] !== $action
            || $input['release'] !== $release) {
            throw new Denied('stale', 409);
        }

        return $site->key()->columns() + [
            'operation_key' => $input['operation'], 'action' => $action,
            'subject_id' => $user->principalId(), 'member_version' => $user->version,
            'package_id' => $input['package'], 'grant_id' => $input['purchase'],
            'desired_version' => $input['version'], 'digest' => $input['digest'],
            'expected_version' => $input['expected'], 'release_id' => $release,
            'input_hash' => hash('sha256', json_encode($input, JSON_THROW_ON_ERROR)),
            'restore_epoch' => $site->physical->restoreEpoch, 'available_at' => DB::raw('clock_timestamp()'),
        ];
    }

    public static function replay(array $row): void
    {
        $match = array_intersect_key($row, array_flip([
            'installation_id', 'site_id', 'action', 'operation_key', 'subject_id', 'input_hash',
        ]));
        if (! DB::table('ext_requests')->where($match)->exists()) {
            throw new Denied('conflict', 409);
        }
    }
}
