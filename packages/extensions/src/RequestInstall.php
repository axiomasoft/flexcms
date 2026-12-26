<?php

declare(strict_types=1);

namespace FlexCMS\Extensions;

use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;

final class RequestInstall
{
    /**
     * The signed server confirmation pins purchase, version, scope and initiating member.
     *
     * @param  array<string, mixed>  $input
     */
    public function handle(SiteScope $site, Viewer $viewer, array $input): string
    {
        $operation = $input['operation'] ?? null;
        if (! is_string($operation)) {
            throw new Denied('invalid', 422);
        }

        return Access::write($site, $viewer, 'install', function (string $release) use ($site, $input, $operation): string {
            $row = self::intent($site, $input, 'install', $release);
            $inserted = DB::table('ext_requests')->insertOrIgnore($row);
            if ($inserted === 0) {
                self::replay($row);

                return $operation;
            }
            Catalog::confirm($site, (object) $row, $release);

            return $operation;
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function intent(SiteScope $site, array $input, string $action, string $release): array
    {
        $user = SiteUser::fromGuard();
        if (! $user instanceof SiteUser || ($input['identity'] ?? null) !== $user->getAuthIdentifier()
            || ($input['action'] ?? null) !== $action || ($input['release'] ?? null) !== $release) {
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

    /** @param array<string, mixed> $row */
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
