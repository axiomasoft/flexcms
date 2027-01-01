<?php

declare(strict_types=1);

namespace Flex\Extensions;

use Flex\Extensions\Contracts\DisablePackageAction;
use Flex\Extensions\Data\PackageIntent;
use Flex\Extensions\Enums\ExtensionAbility;
use Flex\Extensions\Enums\PackageAction;
use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Expression;

/**
 * Persists the extension disable decision inside Extensions' own transaction.
 * Does NOT auto-publish; publication fallback happens explicitly via PublishRelease.
 */
final readonly class DisablePackage implements DisablePackageAction
{
    public function __construct(private ExtensionTransaction $writes) {}

    /** @param array<string, mixed> $input */
    public function handle(
        ExecutionContext $site,
        ?Principal $viewer,
        array $input,
        ?ConnectionInterface $db = null,
    ): string {
        return $this->writes->run($site, $viewer, ExtensionAbility::Disable, static function (ConnectionInterface $conn, string $release, string $subjectId) use ($site, $input): string {
            $intent = PackageIntent::fromInput($site, $subjectId, $input, PackageAction::Disable, $release);
            $expected = $intent->expectedVersion;
            $inserted = $conn->table('ext_requests')->insertOrIgnore($intent->row() + [
                'stage' => 'disabled',
                'history' => '["disabled"]',
                'result_refs' => json_encode(['grant_version' => $expected + 1, 'version' => $expected + 1], JSON_THROW_ON_ERROR),
            ]);
            if ($inserted === 0) {
                RequestInstall::assertReplay($intent, $conn->table('ext_requests')->where($intent->key())->first());

                return $intent->operationKey;
            }
            $updated = Catalog::grant($site, $intent->packageId, $conn)
                ->where('digest', $intent->digest)
                ->where('grant_version', $expected)
                ->where('enabled', true)
                ->whereNull('revoked_at')
                ->update([
                    'enabled' => false,
                    'disabled_at' => new Expression('clock_timestamp()'),
                    'grant_version' => $expected + 1,
                    'updated_at' => new Expression('clock_timestamp()'),
                ]);
            if ($updated !== 1) {
                throw new ExtensionException('stale', 409);
            }

            return $intent->operationKey;
        }, $db);
    }
}
