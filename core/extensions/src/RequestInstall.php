<?php

declare(strict_types=1);

namespace Flex\Extensions;

use Flex\Extensions\Data\PackageIntent;
use Flex\Extensions\Enums\PackageAction;
use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;

final readonly class RequestInstall
{
    public function __construct(private ExtensionTransaction $writes) {}

    /** @param array<string, mixed> $input */
    public function handle(ExecutionContext $scope, ?Principal $actor, array $input, ?ConnectionInterface $db = null): string
    {
        $action = $input['action'] ?? PackageAction::Install->value;
        $action = is_string($action) ? PackageAction::tryFrom($action) : null;
        if ($action === null || $action === PackageAction::Disable) {
            throw new ExtensionException('invalid', 422);
        }

        return $this->writes->run($scope, $actor, $action->ability(), static function (ConnectionInterface $conn, string $release, string $subjectId) use ($scope, $input, $action): string {
            $intent = PackageIntent::fromInput($scope, $subjectId, $input, $action, $release);
            $existing = $conn->table('ext_requests')->where($intent->key())->first();
            if ($existing !== null) {
                self::assertReplay($intent, $existing);

                return $intent->operationKey;
            }

            try {
                $conn->table('ext_requests')->insert($intent->row());
            } catch (QueryException $e) {
                if ((string) $e->getCode() === '23505') {
                    throw new ExtensionException('pending_request_exists', 409, 'A pending request already exists for this package.', $e);
                }
                throw $e;
            }

            Catalog::confirm($scope, $intent, $release, $conn);

            return $intent->operationKey;
        }, $db);
    }

    public static function assertReplay(PackageIntent $intent, ?object $stored): void
    {
        if (($stored->input_hash ?? null) !== $intent->inputHash || ($stored->subject_id ?? null) !== $intent->subjectId
            || ($stored->restore_epoch ?? null) !== $intent->restoreEpoch || ($stored->release_id ?? null) !== $intent->release) {
            throw new ExtensionException('conflict', 409);
        }
    }
}
