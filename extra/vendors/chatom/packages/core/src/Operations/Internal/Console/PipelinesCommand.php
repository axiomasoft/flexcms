<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Console;

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Operations\Internal\Pipeline\CompiledPipeline;
use Chatom\Operations\Internal\Pipeline\CompiledStage;
use Illuminate\Console\Command;
use Packman\Attributes\Internal;

/**
 * Prints the compiled stage graph: `php artisan chatom:pipelines [operation]`.
 */
#[Internal]
final class PipelinesCommand extends Command
{
    protected $signature = 'chatom:pipelines {operation? : e.g. message.send} {--json : Print compiled operations as JSON}';

    protected $description = 'List the compiled operation pipelines (phase, stage id, handler, conditions)';

    public function handle(RuntimeDefinitions $definitions): int
    {
        $operation = $this->argument('operation');
        $selected = is_string($operation) ? [$definitions->pipelines->get($operation)] : array_values($definitions->pipelines->pipelines);

        if ($this->option('json') === true) {
            $this->line(json_encode([
                'operations' => array_map(static fn (CompiledPipeline $pipeline): array => [
                    'operation' => $pipeline->operation,
                    'owner' => $pipeline->owner ?? 'core',
                    'stages' => array_map(static fn (CompiledStage $stage): array => [
                        'phase' => $stage->phase->value,
                        'id' => $stage->id,
                        'handler' => $stage->handler,
                    ], $pipeline->stages),
                ], $selected),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        $lines = is_string($operation)
            ? $definitions->pipelines->get($operation)->describe()
            : $definitions->pipelines->describe();

        foreach ($lines as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }
}
