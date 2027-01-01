<?php

declare(strict_types=1);

namespace Flex\Extensions\Data;

use Flex\Extensions\Enums\PackageAction;
use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Kernel\Support\TypedValue;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Str;
use stdClass;

/** Immutable purchase and requester snapshot, shared by immediate disable and leased installation. */
final readonly class PackageIntent
{
    private function __construct(
        public string $installationId,
        public string $siteId,
        public PackageAction $action,
        public string $operationKey,
        public string $packageId,
        public string $version,
        public int $expectedVersion,
        public string $inputHash,
        public string $restoreEpoch,
        public ?string $subjectId,
        public ?string $entitlementId,
        public ?string $digest,
        public ?string $release,
    ) {}

    /** @param array<string, mixed> $input */
    public static function fromInput(ExecutionContext $scope, string $subjectId, array $input, PackageAction $action, string $release): self
    {
        if (($input['action'] ?? $action->value) !== $action->value
            || ($input['release'] ?? $release) !== $release || ($input['identity'] ?? $subjectId) !== $subjectId) {
            throw new ExtensionException('stale', 409);
        }

        $package = $input['package'] ?? null;
        $version = $input['version'] ?? null;
        $digest = $input['digest'] ?? null;
        $operation = $input['operation'] ?? null;
        $expected = $input['expected'] ?? 0;
        $entitlement = $input['purchase'] ?? null;
        if (! is_string($package) || $package === ''
            || ! is_string($version) || $version === ''
            || ! is_string($digest) || preg_match('/^[0-9a-f]{64}$/D', $digest) !== 1
            || ! is_string($operation) || $operation === ''
            || ! is_int($expected) || $expected < 0 || ! Str::isUuid($subjectId)
            || ($entitlement !== null && (! is_string($entitlement) || ! Str::isUuid($entitlement)))) {
            throw new ExtensionException('invalid', 422);
        }

        return new self(
            $scope->installationId, $scope->scope->scopeId, $action, $operation, $package, $version, $expected,
            hash('sha256', json_encode($input, JSON_THROW_ON_ERROR)), $scope->restoreEpoch, $subjectId, $entitlement, $digest, $release,
        );
    }

    public static function fromRow(stdClass $row): self
    {
        return new self(
            TypedValue::text($row->installation_id, true),
            TypedValue::text($row->site_id, true),
            PackageAction::from(TypedValue::text($row->action, true)),
            TypedValue::text($row->operation_key, true),
            TypedValue::text($row->package_id, true),
            TypedValue::text($row->desired_version, true),
            TypedValue::integer($row->expected_ver),
            TypedValue::text($row->input_hash, true),
            TypedValue::text($row->restore_epoch, true),
            TypedValue::nullableText($row->subject_id, true),
            TypedValue::nullableText($row->entitlement_id, true),
            TypedValue::nullableText($row->digest, true),
            TypedValue::nullableText($row->release_id, true),
        );
    }

    /** @return array<string, string> */
    public function key(): array
    {
        return [
            'installation_id' => $this->installationId,
            'site_id' => $this->siteId,
            'action' => $this->action->value,
            'operation_key' => $this->operationKey,
        ];
    }

    /** @return array<string, mixed> */
    public function row(): array
    {
        return $this->fields() + ['available_at' => new Expression('clock_timestamp()')];
    }

    /** @return array<string, string|int|null> */
    public function fields(): array
    {
        return $this->key() + [
            'package_id' => $this->packageId,
            'desired_version' => $this->version,
            'expected_ver' => $this->expectedVersion,
            'input_hash' => $this->inputHash,
            'restore_epoch' => $this->restoreEpoch,
            'subject_id' => $this->subjectId,
            'entitlement_id' => $this->entitlementId,
            'digest' => $this->digest,
            'release_id' => $this->release,
        ];
    }
}
