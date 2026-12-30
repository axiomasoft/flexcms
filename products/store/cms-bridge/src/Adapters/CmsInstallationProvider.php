<?php

declare(strict_types=1);

namespace FlexStore\CmsBridge\Adapters;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\System\Contracts\InstallationMarkerReader;
use FlexCMS\Trust\Verify\CanonicalJson;
use FlexStore\Core\Contracts\StoreInstallationProvider;
use Illuminate\Database\ConnectionInterface;

final readonly class CmsInstallationProvider implements StoreInstallationProvider
{
    public function __construct(private InstallationMarkerReader $markers) {}

    public function findInstallation(ConnectionInterface $db, ?string $installationId = null, bool $lock = false): ?object
    {
        $row = $this->markers->findInstallation(
            db: $db,
            profile: 'store',
            installationId: $installationId,
            lock: $lock,
        );
        if ($row === null
            || ! property_exists($row, 'installation_id') || ! is_string($row->installation_id)
            || ! property_exists($row, 'restore_epoch') || ! is_string($row->restore_epoch)) {
            return null;
        }

        return (object) [
            'installation_id' => $row->installation_id,
            'restore_epoch' => $row->restore_epoch,
        ];
    }

    public function findCompletedStep(ExecutionContext $context, string $step): ?object
    {
        $row = $this->markers->findCompletedStep($context, $step);
        if ($row === null
            || ! property_exists($row, 'result_refs') || ! is_string($row->result_refs)
            || ! property_exists($row, 'postcondition_digest') || ! is_string($row->postcondition_digest)) {
            return null;
        }

        $refs = CanonicalJson::decodeStrict($row->result_refs);

        return (object) [
            'result_refs' => CanonicalJson::encode($refs),
            'postcondition_digest' => $row->postcondition_digest,
        ];
    }

    public function findCompletedStepsForSites(
        ConnectionInterface $db,
        string $installationId,
        array $siteIds,
        string $step,
        bool $sharedLock = false,
    ): array {
        $out = [];
        foreach ($this->markers->findCompletedStepsForSites($db, $installationId, $siteIds, $step, $sharedLock) as $row) {
            if (! property_exists($row, 'result_refs') || ! is_string($row->result_refs)
                || ! property_exists($row, 'postcondition_digest') || ! is_string($row->postcondition_digest)) {
                continue;
            }
            $out[] = (object) [
                'result_refs' => $row->result_refs,
                'postcondition_digest' => $row->postcondition_digest,
            ];
        }

        return $out;
    }
}
