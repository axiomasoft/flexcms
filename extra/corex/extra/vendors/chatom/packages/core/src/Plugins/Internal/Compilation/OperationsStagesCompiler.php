<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal\Compilation;

use Chatom\Operations\Contracts\ReceiptPolicy;
use Chatom\Operations\Internal\Pipeline\CoreOperations;
use Chatom\Operations\Pipeline\OperationDefinition;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Packman\Attributes\Internal;

/** @phpstan-import-type NormalizedDeclarations from PluginRegistrar */
#[Internal]
final readonly class OperationsStagesCompiler
{
    public function __construct(private ContributionChecks $checks) {}

    /**
     * @param  array<string, array{class: string, manifest: PluginManifest, declarations: NormalizedDeclarations}>  $enabled
     * @return array{stages: list<StageDefinition>, stageOwners: array<string, string>, operations: list<OperationDefinition>, operationOwners: array<string, string>}
     */
    public function compile(array $enabled): array
    {
        foreach (CoreOperations::definitions() as $operation) {
            $this->checks->reserve('operation', $operation->id);
            foreach ($operation->stages as $stage) {
                $this->checks->reserve('stage', $stage->id);
            }
        }
        foreach ($enabled as $id => $node) {
            $declarations = $node['declarations'];

            foreach ($declarations['stages'] ?? [] as $stage) {
                if ($stage->handler !== null) {
                    $this->checks->checkNamespace($id, $node, 'stage', $stage->handler);
                }
            }

            foreach ($declarations['operations'] ?? [] as $operation) {
                $segment = PluginGraphCompiler::operationSegment($id);
                $shortId = substr_count($operation->id, '.') === 1 && str_starts_with($operation->id, $segment.'.');

                if (! $shortId && ! str_starts_with($operation->id, $id.'.')) {
                    $this->checks->problems[] = "PLUGIN_FOREIGN_OPERATION {$id} operation {$operation->id} must start with \"{$segment}.\" or \"{$id}.\"";
                }

                if ($operation->command === null || ! class_exists($operation->command)) {
                    $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} operation {$operation->id} names no command class";
                } else {
                    $this->checks->checkNamespace($id, $node, 'operation', $operation->command);
                }

                if ($operation->receipts !== null) {
                    $this->checks->checkClass($id, $node, 'operation', $operation->receipts, ReceiptPolicy::class);
                }
            }
        }

        $stages = [];
        $stageOwners = [];
        $operations = [];
        $operationOwners = [];

        foreach ($enabled as $id => $node) {
            $declarations = $node['declarations'];

            foreach ($declarations['stages'] ?? [] as $stage) {
                $this->checks->claim('stage', $stage->id, $id);
                $stages[] = $stage;
                $stageOwners[$stage->id] ??= $id;
            }

            foreach ($declarations['operations'] ?? [] as $operation) {
                if ($this->checks->claim('operation', $operation->id, $id)) {
                    $operations[] = $operation;
                    $operationOwners[$operation->id] = $id;
                }
            }
        }

        return [
            'stages' => $stages,
            'stageOwners' => $stageOwners,
            'operations' => $operations,
            'operationOwners' => $operationOwners,
        ];
    }
}
