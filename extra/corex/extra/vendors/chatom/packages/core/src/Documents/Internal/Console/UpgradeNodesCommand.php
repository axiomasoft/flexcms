<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Console;

use Chatom\Configuration\Internal\Settings\MessageLimits;
use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\Internal\Services\DocumentValidator;
use Chatom\Documents\Internal\Services\NodeVersioning;
use Chatom\Documents\NodeDefinition;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Chatom\Support\Internal\Values;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Packman\Attributes\Internal;
use Throwable;

/**
 * Eagerly upgrades stored document nodes of older versions to their current version. Reads upgrade lazily anyway;
 * this command makes the stored data current. A message is rewritten with one `UPDATE … WHERE id = ? AND revision = ?`
 * (a concurrent edit wins and is counted as a conflict); a node whose upgrade or decode fails leaves its message
 * untouched and the command exits 1.
 */
#[Internal]
final class UpgradeNodesCommand extends Command
{
    protected $signature = 'chatom:nodes:upgrade
        {--node= : Slug of one node (default: every node that has an upgrade chain)}
        {--space=* : Space ids to scan (default: every space)}
        {--chunk=500 : Messages read per chunk (at most 1000)}
        {--dry-run : Count what would be upgraded and write nothing}';

    protected $description = 'Upgrade stored document nodes of older versions to their current version';

    public function handle(NodeRegistry $nodes, SpaceDefinitions $spaces, SpaceTransactions $transactions, MessageLimits $limits): int
    {
        $chunk = filter_var($this->option('chunk'), FILTER_VALIDATE_INT);

        if ($chunk === false || $chunk < 1 || $chunk > 1000) {
            $this->components->error('The --chunk option must be an integer from 1 to 1000.');

            return self::FAILURE;
        }
        $targets = $this->targets($nodes);
        $scope = $this->spaces($spaces);

        if ($targets === null || $scope === null) {
            return self::FAILURE;
        }
        $dryRun = $this->option('dry-run');
        $failed = false;

        foreach ($targets as $definition) {
            $counts = ['scanned' => 0, 'upgraded' => 0, 'conflicts' => 0, 'invalid' => 0];
            $visited = [];

            foreach ($scope as $space) {
                $location = $space->connectionName().'|'.$space->table('messages');

                if (isset($visited[$location])) {
                    continue;
                }
                $visited[$location] = true;
                $this->scan($nodes, $transactions, new DocumentValidator($limits, $nodes), $space, $definition, $chunk, $dryRun, $counts);
            }
            $this->line("chatom:nodes:upgrade node={$definition->slug} scanned={$counts['scanned']} upgraded={$counts['upgraded']} conflicts={$counts['conflicts']} invalid={$counts['invalid']}");
            $failed = $failed || $counts['invalid'] > 0;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return list<NodeDefinition>|null null after reporting an unknown --node */
    private function targets(NodeRegistry $nodes): ?array
    {
        $slug = $this->option('node');

        if (is_string($slug) && $slug !== '') {
            if (! $nodes->has($slug)) {
                $this->components->error("Node [{$slug}] is not registered.");

                return null;
            }

            return [$nodes->get($slug)];
        }

        return array_values(array_filter($nodes->all(), static fn (NodeDefinition $definition): bool => $definition->version > 1));
    }

    /** @return list<Space>|null null after reporting an unknown --space */
    private function spaces(SpaceDefinitions $spaces): ?array
    {
        /** @var list<string> $ids */
        $ids = array_values(array_filter($this->option('space'), is_string(...)));

        if ($ids === []) {
            return $spaces->all();
        }
        $scope = [];

        foreach ($ids as $id) {
            if (! $spaces->has(SpaceId::from($id))) {
                $this->components->error("Space [{$id}] is not defined.");

                return null;
            }
            $scope[] = $spaces->get(SpaceId::from($id));
        }

        return $scope;
    }

    /** @param array{scanned: int, upgraded: int, conflicts: int, invalid: int} $counts */
    private function scan(NodeRegistry $nodes, SpaceTransactions $transactions, DocumentValidator $validator, Space $space, NodeDefinition $definition, int $chunk, bool $dryRun, array &$counts): void
    {
        $connection = $transactions->connection(SpaceId::from($space->getId()));

        if (! $connection->getSchemaBuilder()->hasTable($space->table('messages'))) {
            return;
        }
        $class = $space->model('message');
        /** @var Model $model */
        $model = new $class;
        $transactions->assertSame(space: $space->spaceId(), model: $model);
        $versioning = new NodeVersioning($nodes);

        $model->newQuery()->chunkById($chunk, function (Collection $messages) use ($model, $nodes, $validator, $versioning, $definition, $dryRun, &$counts): void {
            foreach ($messages as $message) {
                $content = $message->getAttribute('content');

                if (! is_array($content) || ($content['type'] ?? null) !== 'doc') {
                    continue;
                }
                $document = MessageDocument::fromArray(Values::record($content));
                [$upgraded, $failed, $changed] = $versioning->upgradeDocument($document, $definition->slug);

                if ($changed === [] && $failed === []) {
                    continue;
                }
                $counts['scanned']++;

                if ($failed !== [] || ! $this->decodes($nodes, $definition, $changed) || ! $this->withinBounds($validator, $upgraded)) {
                    $counts['invalid']++;

                    continue;
                }

                if ($dryRun) {
                    $counts['upgraded']++;

                    continue;
                }
                $affected = $model->newQuery()->toBase()
                    ->where($model->getKeyName(), $message->getKey())
                    ->where('revision', $message->getAttribute('revision'))
                    ->update(['content' => json_encode($upgraded->toArray(), JSON_THROW_ON_ERROR)]);
                $counts[$affected === 1 ? 'upgraded' : 'conflicts']++;
            }
        });
    }

    /** The upgraded document keeps the size bound an edit enforces. */
    private function withinBounds(DocumentValidator $validator, MessageDocument $upgraded): bool
    {
        try {
            $validator->enforceByteBound($upgraded);
        } catch (MessageRejectedException) {
            return false;
        }

        return true;
    }

    /**
     * The upgraded data decodes into the node's payload and passes its rules — the gate a send passes.
     *
     * @param  list<array<string, mixed>>  $upgraded  attrs of the upgraded nodes
     */
    private function decodes(NodeRegistry $nodes, NodeDefinition $definition, array $upgraded): bool
    {
        if (! $nodes->hasPayload($definition)) {
            return true;
        }

        foreach ($upgraded as $attrs) {
            /** @var array<string, mixed> $data */
            $data = is_array($attrs['data'] ?? null) ? $attrs['data'] : [];

            try {
                $payload = $nodes->decode($definition, $data);

                if ($payload instanceof MessageNodePayload && Validator::make($data, $payload->rules())->fails()) {
                    return false;
                }
            } catch (Throwable) {
                return false;
            }
        }

        return true;
    }
}
