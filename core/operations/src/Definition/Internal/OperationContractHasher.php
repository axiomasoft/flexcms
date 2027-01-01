<?php

declare(strict_types=1);

namespace Flex\Operations\Definition\Internal;

use Flex\Foundation\Invocation\Data\OperationBinding;
use Flex\Operations\Validation\Laravel\JsonCanonical;
use Packman\Attributes\Internal;
use Packman\Modules\Data\Extenders\Api;

/** Canonical operation-contract/2 hash. Excludes activation, host and time. */
#[Internal]
final class OperationContractHasher
{
    public static function hash(Api $api, string $registryFingerprint, ?OperationBinding $binding = null): string
    {
        $payload = [
            'schema' => 'operation-contract/2',
            'registryFingerprint' => $registryFingerprint,
            'module' => $api->declaringModule,
            'id' => $api->operationId,
            'version' => $api->version,
            'mode' => $api->operationMode,
            'method' => $api->method,
            'path' => $api->path,
            'ability' => $api->ability,
            'handler' => $api->handler,
            'scopes' => self::sorted($api->requiredScopes),
            'idempotency' => $api->idempotencyRequirement,
            'effectMode' => $api->effectMode,
            'readFields' => self::sorted($api->readFields),
            'writeFields' => self::sorted($api->writeFields),
            'pagination' => $api->pagination,
            'capabilities' => self::sorted($api->capabilities),
            'deprecation' => $api->deprecation,
            'executionSupported' => $api->executionSupported,
            'requestSchema' => JsonCanonical::encode($api->requestSchema),
            'responseSchema' => JsonCanonical::encode($api->responseSchema),
            'successStatus' => $api->successStatus,
            'inputRules' => $api->inputRules,
        ];

        if ($binding !== null) {
            $policy = $binding->operation;
            $payload['policy'] = [
                'audience' => $binding->schema?->audience->value,
                'transactional' => $policy->transactional,
                'timeoutMs' => $policy->defaultTimeoutMs,
                'hitl' => $policy->hitl->value,
                'idempotency' => $policy->idempotency->value,
                // MCP category determines admission for delegated AI callers.
                'mcp' => $binding->mcp === null ? null : [
                    'category' => $binding->schema?->mcpCategory,
                    'exposure' => get_object_vars($binding->mcp),
                ],
            ];
        }

        if ($api->cost !== null) {
            $payload['cost'] = $api->cost;
        }

        return hash('sha256', JsonCanonical::encode($payload));
    }

    /**
     * @param  list<string>|null  $values
     * @return list<string>|null
     */
    private static function sorted(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }

        $copy = $values;
        sort($copy);

        return $copy;
    }
}
