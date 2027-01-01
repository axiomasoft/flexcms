<?php

declare(strict_types=1);

namespace Flex\Content\Console;

use Flex\Content\Blueprints\Compiler\CompileType;
use Flex\Content\Blueprints\Compiler\FormProposal;
use Flex\Content\Blueprints\Compiler\ProposalImporter;
use Flex\Content\Blueprints\Compiler\SchemaSnapshot;
use Flex\Content\Blueprints\Exceptions\SchemaCompileException;
use Flex\Content\Blueprints\TypeDefinition;
use Illuminate\Console\Command;
use JsonException;

/**
 * CLI entrypoint connecting ProposalImporter, ProposalDiffBuilder, and
 * ProposalPhpAstVerifier to import a studio FormProposal without web DDL.
 */
final class ImportBlueprintProposalCommand extends Command
{
    #[\Override]
    protected $signature = 'flex:blueprint:import-proposal
        {blueprint : Path to blueprint PHP file returning a TypeDefinition or declaring a class with describe()}
        {proposal : Path to JSON FormProposal file}
        {--lock= : Optional path to previous schema.lock JSON file (computed from base type if omitted)}
        {--class= : Optional expected blueprint class name for AST verification}
        {--json : Emit machine-readable JSON output}';

    #[\Override]
    protected $description = 'Imports a Blueprint FormProposal into a verified unified PHP diff and ChangePlan (off-web).';

    public function handle(ProposalImporter $importer, CompileType $compiler): int
    {
        $blueprintPath = trim($this->argument('blueprint'));
        $proposalPath = trim($this->argument('proposal'));

        if (! is_file($blueprintPath) || ! is_readable($blueprintPath)) {
            return $this->failWith('blueprint_not_found', "Blueprint file not found or unreadable: {$blueprintPath}");
        }
        if (! is_file($proposalPath) || ! is_readable($proposalPath)) {
            return $this->failWith('proposal_not_found', "Proposal file not found or unreadable: {$proposalPath}");
        }

        $basePhpSource = file_get_contents($blueprintPath);
        if (! is_string($basePhpSource)) {
            return $this->failWith('blueprint_unreadable', "Failed reading blueprint file: {$blueprintPath}");
        }

        $proposalRaw = file_get_contents($proposalPath);
        if (! is_string($proposalRaw)) {
            return $this->failWith('proposal_unreadable', "Failed reading proposal file: {$proposalPath}");
        }

        try {
            /** @var mixed $decodedProposal */
            $decodedProposal = json_decode($proposalRaw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return $this->failWith('invalid_proposal_json', 'Proposal file contains invalid JSON: '.$e->getMessage());
        }
        if (! is_array($decodedProposal)) {
            return $this->failWith('invalid_proposal_json', 'Proposal JSON root must be an object.');
        }

        $expectedClassOpt = $this->option('class');
        $expectedClass = is_string($expectedClassOpt) && trim($expectedClassOpt) !== '' ? trim($expectedClassOpt) : null;

        try {
            $baseType = $this->loadBaseType($blueprintPath, $expectedClass);
            $lockOpt = $this->option('lock');
            $previousLock = is_string($lockOpt) && trim($lockOpt) !== ''
                ? SchemaSnapshot::fromFile(trim($lockOpt))
                : $compiler->handle($baseType)->lock;

            $payloadRaw = $decodedProposal['payload'] ?? [];
            /** @var array<string, mixed> $payload */
            $payload = [];
            if (is_array($payloadRaw)) {
                foreach ($payloadRaw as $k => $v) {
                    $payload[(string) $k] = $v;
                }
            }

            $proposal = new FormProposal(
                baseDigest: is_string($decodedProposal['baseDigest'] ?? null) ? $decodedProposal['baseDigest'] : '',
                operation: is_string($decodedProposal['operation'] ?? null) ? $decodedProposal['operation'] : '',
                fieldId: is_string($decodedProposal['fieldId'] ?? null) ? $decodedProposal['fieldId'] : '',
                payload: $payload,
                channel: is_string($decodedProposal['channel'] ?? null) ? $decodedProposal['channel'] : 'studio_cli',
                executeDirectDdl: ($decodedProposal['executeDirectDdl'] ?? false) === true,
            );

            $basePath = $this->laravel->basePath();
            $relativePath = str_starts_with($blueprintPath, $basePath.'/')
                ? substr($blueprintPath, strlen($basePath) + 1)
                : basename($blueprintPath);

            $plan = $importer->handle(
                proposal: $proposal,
                baseType: $baseType,
                previousLock: $previousLock,
                inWebContext: false,
                basePhpSource: $basePhpSource,
                sourceRelativePath: $relativePath,
                expectedClassName: $expectedClass,
            );
        } catch (SchemaCompileException $e) {
            return $this->failWith($e->errorCode, $e->getMessage(), $e->context);
        }

        $result = [
            'ok' => true,
            'typeKey' => $plan->lock->typeKey,
            'planDigest' => $plan->planDigest,
            'lockDigest' => $plan->lock->digest,
            'schemaVersion' => $plan->lock->schemaVersion,
            'sqlStatements' => $plan->sqlStatements,
            'phpPatch' => $plan->phpPatch,
        ];

        if ($this->option('json') === true) {
            $this->output->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->info("Imported proposal for {$plan->lock->typeKey} (plan={$plan->planDigest})");
        if ($plan->phpPatch !== null) {
            $this->line($plan->phpPatch);
        }

        return self::SUCCESS;
    }

    private function loadBaseType(string $path, ?string $expectedClass): TypeDefinition
    {
        $declaredBefore = get_declared_classes();
        /** @var mixed $loaded */
        $loaded = require $path;

        if ($loaded instanceof TypeDefinition) {
            return $loaded;
        }

        $candidates = $expectedClass !== null ? [$expectedClass] : array_values(array_diff(get_declared_classes(), $declaredBefore));
        foreach ($candidates as $className) {
            if (! class_exists($className)) {
                continue;
            }
            if (is_callable([$className, 'describe'])) {
                /** @var mixed $def */
                $def = $className::describe();
                if ($def instanceof TypeDefinition) {
                    return $def;
                }
            }
            if (is_callable([$className, 'definition'])) {
                /** @var mixed $def */
                $def = $className::definition();
                if ($def instanceof TypeDefinition) {
                    return $def;
                }
            }
        }

        throw new SchemaCompileException(
            'invalid_blueprint_file',
            "Blueprint file '{$path}' must return a TypeDefinition or declare a class with static describe()/definition().",
        );
    }

    /** @param array<string, mixed> $context */
    private function failWith(string $errorCode, string $message, array $context = []): int
    {
        if ($this->option('json') === true) {
            $this->output->writeln(json_encode([
                'ok' => false,
                'errorCode' => $errorCode,
                'error' => $message,
                'context' => $context,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } else {
            $this->error("[{$errorCode}] {$message}");
        }

        return self::FAILURE;
    }
}
