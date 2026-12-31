<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Messaging\Internal\Commands;

use DateInterval;
use FlexCMS\Foundation\Config\Data\CoreOptions;
use FlexCMS\Foundation\Messaging\Internal\BatchedDelete;
use FlexCMS\Outbox\Classic\ClassicOutboxSchema;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionResolverInterface;
use Packman\Attributes\Internal;
use Psr\Clock\ClockInterface;

/**
 * Prunes terminal outbox rows from `sys_outbox_events`.
 *
 * @internal Console commands are outside the supported PHP API.
 */
#[Internal]
final class PruneOutboxMessages extends Command
{
    protected $signature = 'corex:messaging:prune
        {--published-older-than= : DateInterval-parseable age for sent rows (default: corex.messaging.outbox_retention)}
        {--dead-older-than= : DateInterval-parseable age for failed rows (default: corex.messaging.dead_retention)}
        {--database= : Connection to prune (default: the app default)}
        {--batch= : Rows deleted per statement (default: 1000)}';

    protected $description = 'Delete terminal sys_outbox_events rows older than their retention window.';

    public function handle(ClockInterface $clock, CoreOptions $options, ConnectionResolverInterface $connections): int
    {
        /** @var string|null $publishedOption */
        $publishedOption = $this->option('published-older-than');
        /** @var string|null $deadOption */
        $deadOption = $this->option('dead-older-than');
        /** @var string|null $connection */
        $connection = $this->option('database');

        $published = $publishedOption ?? $options->messagingOutboxRetention;
        $dead = $deadOption ?? $options->messagingDeadRetention;
        $batch = BatchedDelete::batchOption($this->option('batch'));
        $now = $clock->now();
        $table = ClassicOutboxSchema::EVENTS_TABLE;

        $prunedPublished = BatchedDelete::run(query: $connections->connection($connection)->table($table)
            ->where('status', 'sent')
            ->where('processed_at', '<', $now->sub(DateInterval::createFromDateString($published))), key: 'event_id', batch: $batch);

        $prunedDead = BatchedDelete::run(query: $connections->connection($connection)->table($table)
            ->where('status', 'failed')
            ->where('available_at', '<', $now->sub(DateInterval::createFromDateString($dead))), key: 'event_id', batch: $batch);

        $this->info(sprintf(
            'Outbox retention: pruned %d sent (older than %s) and %d failed (older than %s).',
            $prunedPublished,
            $published,
            $prunedDead,
            $dead,
        ));

        return self::SUCCESS;
    }
}
