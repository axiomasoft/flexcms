<?php

declare(strict_types=1);

namespace Flex\Operations\Definition\Laravel;

use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Data\OperationBinding;
use Flex\Foundation\Invocation\Data\OperationSignature;
use Flex\Foundation\Invocation\Enums\OperationAudience;
use Flex\Foundation\Invocation\OperationDefinitionValidator;
use Flex\Operations\Definition\Data\Operation;
use Flex\Operations\Definition\Enums\OperationMode;
use Flex\Operations\Definition\Internal\OperationContractHasher;
use Flex\Operations\Idempotency\Enums\IdempotencyRequirement;
use Flex\Operations\Invocation\Enums\InputEnvelope;
use LogicException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Modules\Data\Extenders\Api;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class OperationFactory
{
    public static function fromDeclaration(Api $api, string $registryFingerprint = ''): Operation
    {
        // Validation normalizes a declaration. Keep the shared compiled
        // snapshot untouched when a new request builds its catalogue.
        return self::project(clone $api, $registryFingerprint);
    }

    public static function fromBinding(OperationBinding $binding, string $module, string $registryFingerprint = ''): Operation
    {
        return self::project($binding->declaration($module), $registryFingerprint, $binding);
    }

    private static function project(Api $api, string $registryFingerprint, ?OperationBinding $binding = null): Operation
    {
        OperationDefinitionValidator::validate($api);

        if ($api->declaringModule === null || ! is_string($api->handler)
            || (! is_a($api->handler, OperationHandler::class, true) && ! OperationSignature::supports($api->handler))) {
            throw new LogicException('API operation must have compiled ownership and a handler with a public handle() method.');
        }

        $cost = $api->cost;

        if ($cost !== null) {
            foreach ($cost as $key => $weight) {
                if (! is_string($key) || ! is_int($weight)) {
                    throw new LogicException('Cost recipe must contain integer weights.');
                }
            }
        }

        $mcp = $binding?->mcp;
        $policy = $binding?->operation;

        /** @var array<string, int>|null $cost */
        return new Operation(
            module: $api->declaringModule,
            id: $api->operationId,
            version: $api->version,
            method: $api->method,
            path: $api->path,
            ability: $api->ability,
            handler: $api->handler,
            requestSchema: JsonDocuments::capture($api->requestSchema),
            responseSchema: JsonDocuments::capture($api->responseSchema),
            inputRules: $api->inputRules,
            successStatus: $api->successStatus,
            mode: OperationMode::from($api->operationMode),
            requiredScopes: $api->requiredScopes,
            idempotency: IdempotencyRequirement::from($api->idempotencyRequirement),
            readFields: $api->readFields,
            writeFields: $api->writeFields,
            pagination: JsonDocuments::nullable($api->pagination),
            capabilities: $api->capabilities,
            deprecation: $api->deprecation,
            contractHash: OperationContractHasher::hash($api, $registryFingerprint, $binding),
            effectMode: $api->effectMode,
            executionSupported: $api->executionSupported,
            cost: $cost,
            inputEnvelope: InputEnvelope::forMethod($api->method),
            audience: $binding->schema->audience ?? OperationAudience::Admin,
            mcp: $mcp !== null,
            mcpCategory: $binding->schema->mcpCategory ?? 'read',
            description: $mcp->description ?? $policy->summary ?? '',
            readOnlyHint: $mcp->readOnlyHint ?? ! ($policy->mutation ?? false),
            destructiveHint: $mcp->destructiveHint ?? false,
            idempotentHint: $mcp->idempotentHint ?? true,
            openWorldHint: $mcp->openWorldHint ?? false,
            requiresElicitation: $policy?->hitl->requiresConfirmation() ?? false,
            defaultTimeoutMs: $policy?->defaultTimeoutMs,
            idempotencyRetentionSeconds: $policy?->idempotency->retentionSeconds(),
        );
    }
}
