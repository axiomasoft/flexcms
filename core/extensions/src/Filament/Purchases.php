<?php

declare(strict_types=1);

namespace Flex\Extensions\Filament;

use Flex\Extensions\Access;
use Flex\Extensions\Catalog;
use Flex\Extensions\Contracts\DisablePackageAction;
use Flex\Extensions\Contracts\PublicationHeadReader;
use Flex\Extensions\Data\PackagePurchase;
use Flex\Extensions\Enums\ActivationProfile;
use Flex\Extensions\Enums\PackageAction;
use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Extensions\RequestInstall;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Kernel\Support\TypedValue;
use Flex\System\Contracts\InstallationMarkerReader;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use JsonException;

final readonly class Purchases
{
    public function __construct(
        private ExecutionContext $scope,
        private Guard $guard,
        private Access $access,
        private ConnectionInterface $db,
        private ActivationProfile $profile,
        private InstallationMarkerReader $installations,
        private StringEncrypter $tokens,
        private RequestInstall $install,
        private DisablePackageAction $disable,
        private ?PublicationHeadReader $publication = null,
    ) {}

    /**
     * The package inventory is shared. Only a matching site grant indicates an enabled package.
     * Fetch each set once, including purchases that have not yet been installed.
     *
     * @return array<string, array{package_id: string, version: string, kind: string, status: string, publisher: string, action: ?string, confirmation: ?string}>
     */
    public function rows(): array
    {
        $actor = $this->guard->user();
        if (! $actor instanceof Principal || $this->scope->scope->scopeType !== 'site' || $this->scope->installationId === '') {
            return [];
        }

        $grants = Catalog::grants($this->scope, $this->db)->get()->keyBy('package_id');
        $rows = [];
        foreach ($this->db->table('ext_packages')
            ->where('installation_id', $this->scope->installationId)
            ->orderBy('package_id')
            ->get(['package_id', 'version', 'kind', 'status', 'publisher', 'digest']) as $row) {
            $id = TypedValue::text($row->package_id, true);
            $grant = $grants->get($id);
            $current = ($grant->digest ?? null) === $row->digest;
            if (! $current && ($rows[$id]['status'] ?? null) === 'enabled') {
                continue;
            }
            $status = TypedValue::text($row->status, true);
            if ($current && $status === 'active') {
                $status = ($grant->enabled ?? false) === true && ($grant->revoked_at ?? null) === null ? 'enabled' : 'disabled';
            }
            $rows[$id] = [
                'package_id' => $id,
                'version' => TypedValue::text($row->version, true),
                'kind' => TypedValue::text($row->kind, true),
                'status' => $status,
                'publisher' => TypedValue::text($row->publisher, true),
                'action' => null,
                'confirmation' => null,
            ];
        }

        $permissions = [];
        $release = null;
        $generation = null;
        $generationLoaded = false;
        foreach (Catalog::purchases($this->scope, $this->db)->get() as $row) {
            $purchase = PackagePurchase::fromRow($row);
            if (! $this->profile->accepts($purchase->profile)) {
                continue;
            }
            $id = $purchase->packageId;
            $grant = $grants->get($id);
            if (($grant->revoked_at ?? null) !== null) {
                continue;
            }

            $action = match (true) {
                ($grant->enabled ?? false) === true => PackageAction::Disable,
                ($grant->digest ?? null) === $purchase->digest => PackageAction::Enable,
                default => PackageAction::Install,
            };
            $permissions[$action->value] ??= $this->access->allowed($this->scope, $actor, $action->ability());
            if (! $permissions[$action->value]) {
                continue;
            }
            $release ??= $this->installations->activeRelease($this->scope->installationId);
            if ($release === null || $release === '') {
                throw new ExtensionException('forbidden', 403);
            }
            $disable = $action === PackageAction::Disable;
            if ($disable && ! $generationLoaded) {
                $generation = $this->publication?->currentGeneration($this->scope);
                $generationLoaded = true;
            }
            $version = $purchase->version !== '' ? $purchase->version : ($rows[$id]['version'] ?? '');
            $input = [
                'action' => $action->value,
                'identity' => $actor->principalId(),
                'installation' => $this->scope->installationId,
                'site' => $this->scope->scope->scopeId,
                'epoch' => $this->scope->restoreEpoch,
                'purchase' => $purchase->entitlementId,
                'package' => $id,
                'version' => $version,
                'expected' => TypedValue::integer($grant->grant_version ?? 0),
                'digest' => $disable ? TypedValue::text($grant->digest ?? null, true) : $purchase->digest,
                'release' => $release,
                'generation' => $disable ? $generation : null,
                'operation' => (string) Str::uuid7(),
            ];
            $rows[$id] = [
                'package_id' => $id,
                'version' => $version,
                'kind' => $rows[$id]['kind'] ?? 'data',
                'status' => $rows[$id]['status'] ?? 'available',
                'publisher' => $purchase->publisher,
                'action' => $action->value,
                'confirmation' => $this->tokens->encryptString(json_encode($input, JSON_THROW_ON_ERROR)),
            ];
        }

        return $rows;
    }

    public function submit(PackageAction $action, mixed $confirmation): void
    {
        if (! is_string($confirmation) || strlen($confirmation) > 4096) {
            throw new ExtensionException('invalid', 422);
        }
        try {
            $input = json_decode($this->tokens->decryptString($confirmation), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException $e) {
            throw new ExtensionException('invalid', 422, previous: $e);
        }
        $actor = $this->guard->user();
        if (! is_array($input) || ! $actor instanceof Principal || ($input['action'] ?? null) !== $action->value
            || ($input['identity'] ?? null) !== $actor->principalId()
            || ($input['installation'] ?? null) !== $this->scope->installationId
            || ($input['site'] ?? null) !== $this->scope->scope->scopeId
            || ($input['epoch'] ?? null) !== $this->scope->restoreEpoch) {
            throw new ExtensionException('forbidden', 403);
        }

        /** @var array<string, mixed> $input */
        if ($action === PackageAction::Disable) {
            $this->disable->handle($this->scope, $actor, $input);

            return;
        }

        $this->install->handle($this->scope, $actor, $input);
    }
}
