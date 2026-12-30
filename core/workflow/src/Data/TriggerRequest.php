<?php

declare(strict_types=1);

namespace FlexCMS\Workflow\Data;

use FlexCMS\Foundation\Context\Data\TenantContext;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\JsonDocument;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class TriggerRequest
{
    /** Immutable JSON value. */
    public function __construct(public TenantContext $context, public DataScope $scope, public string $module, public string $entityHandle, public string $eventId, public string $eventName, public string $subjectRef, public string $definitionRef, public string $versionRef, public JsonDocument $scalarSnapshot, public string $requestKey, public ?string $effectKey = null) {}

    public function definition(): DefinitionRequest
    {
        return new DefinitionRequest(context: $this->context, module: $this->module, entityHandle: $this->entityHandle, eventName: $this->eventName, definitionRef: $this->definitionRef, versionRef: $this->versionRef);
    }
}
