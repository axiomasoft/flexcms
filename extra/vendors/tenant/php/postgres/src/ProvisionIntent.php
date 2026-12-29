<?php

declare(strict_types=1);

namespace Tenant\Postgres;

use InvalidArgumentException;
use Packman\Attributes\Api;
use Tenant\Postgres\Internal\Claim\CanonicalIntent;

#[Api(since: '1.0')]
final readonly class ProvisionIntent
{
    /** @param array<string, mixed> $parameters */
    public function __construct(
        public string $hostIntentRef,
        public string $clusterId,
        public string $templateId,
        public int $templateVersion,
        public string $manifestHash,
        public array $parameters,
    ) {
        if ($hostIntentRef === '' || strlen($hostIntentRef) > 128 || str_contains($hostIntentRef, '://')
            || preg_match('/[\x00-\x1f\x7f]/', $hostIntentRef) === 1
            || $templateVersion < 1 || preg_match('/^[a-f0-9]{64}$/D', $manifestHash) !== 1) {
            throw new InvalidArgumentException('Invalid provisioning intent.');
        }
        foreach ([$clusterId, $templateId] as $uuid) {
            if (! CanonicalIntent::uuid($uuid)) {
                throw new InvalidArgumentException('Invalid frozen identifier.');
            }
        }
        CanonicalIntent::canonical($parameters);
    }

    public function digest(): string
    {
        return CanonicalIntent::digest([
            'schemaVersion' => 1,
            'operationKind' => 'provision',
            'hostIntentRef' => $this->hostIntentRef,
            'clusterBinding' => $this->clusterId,
            'templateRef' => $this->templateId,
            'templateVersion' => $this->templateVersion,
            'manifestHash' => $this->manifestHash,
            'parameters' => $this->parameters,
        ]);
    }
}
