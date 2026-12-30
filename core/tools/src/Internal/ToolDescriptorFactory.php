<?php

declare(strict_types=1);

namespace FlexCMS\Tools\Internal;

use FlexCMS\Foundation\Data\Laravel\JsonDocuments;
use FlexCMS\Operations\Validation\Laravel\JsonObjectFactory;
use FlexCMS\Tools\Data\ToolDescriptor;
use LogicException;
use Packman\Attributes\Internal;
use Packman\Modules\Data\Extenders\Api;

#[Internal]
final class ToolDescriptorFactory
{
    public static function fromDeclaration(Api $api): ToolDescriptor
    {
        if ($api->mode !== 'tool' || $api->declaringModule === null) {
            throw new LogicException('ToolDescriptor requires a compiled tool declaration.');
        }
        ToolName::assertCanonical($api->toolCode);
        ToolName::assertVersion($api->toolVersion);
        $inputSchema = JsonObjectFactory::fromSchemaArray($api->requestSchema);
        $outputSchema = JsonObjectFactory::fromSchemaArray($api->responseSchema);

        return new ToolDescriptor(module: $api->declaringModule, code: $api->toolCode, toolVersion: $api->toolVersion, wireName: ToolName::wireName(code: $api->toolCode, version: $api->toolVersion), title: $api->title, description: $api->description, ability: $api->ability, sideEffect: $api->sideEffect, idempotency: $api->idempotency, inputSchema: $inputSchema, outputSchema: $outputSchema, schemaProfile: ToolDescriptor::SCHEMA_PROFILE, contractHash: ToolContractHasher::hash($api), operationRef: $api->operationRef, availability: JsonDocuments::capture($api->availability));
    }
}
