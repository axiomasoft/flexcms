<?php

declare(strict_types=1);

namespace Chatom\Documents\Testing;

use Chatom\Configuration\Internal\Settings\MessageLimits;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\Internal\Services\DocumentValidator;
use Chatom\Documents\Internal\Services\NodeVersioning;
use Chatom\Documents\NodeDefinition;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Production document validation and registry wiring for package fixtures. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class DocumentTesting
{
    /** @param array<string, NodeDefinition> $definitions */
    public static function validate(MessageDocument $document, array $definitions): void
    {
        new DocumentValidator(resolve(MessageLimits::class), new NodeRegistry($definitions))->validate($document);
    }

    /** @param array<string, NodeDefinition> $definitions */
    public static function validateEdit(MessageDocument $document, MessageDocument $stored, array $definitions): MessageDocument
    {
        return new DocumentValidator(resolve(MessageLimits::class), new NodeRegistry($definitions))->validateEdit($document, $stored);
    }

    /**
     * @param  array<string, mixed>  $attrs
     * @param  array<string, NodeDefinition>  $definitions
     * @return array{status: string, reason: ?string, version: int, data: array<string, mixed>, upgraded: bool}
     */
    public static function standing(array $attrs, array $definitions): array
    {
        $standing = new NodeVersioning(new NodeRegistry($definitions))->standing($attrs);

        return ['status' => $standing->status, 'reason' => $standing->reason, 'version' => $standing->version, 'data' => $standing->data, 'upgraded' => $standing->upgraded];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function upgrade(NodeDefinition $definition, int $from, array $data): array
    {
        return (new NodeRegistry)->upgrade($definition, $from, $data);
    }

    public static function register(NodeDefinition $definition): void
    {
        app()->instance(NodeRegistry::class, resolve(NodeRegistry::class)->with($definition));
    }

    public static function registered(): NodeRegistryView
    {
        return resolve(NodeRegistry::class);
    }

    /** @param list<NodeDefinition> $definitions */
    public static function nodes(array $definitions): NodeRegistryView
    {
        return new NodeRegistry(array_column(PluginGraphCompiler::coreNodes(), null, 'slug'))->with(...$definitions);
    }
}
