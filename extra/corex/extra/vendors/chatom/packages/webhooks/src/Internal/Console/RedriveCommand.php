<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Console;

use Chatom\Actors\Data\ActorRef;
use Chatom\Webhooks\Internal\Services\DlqRedrive;
use Illuminate\Console\Command;
use Packman\Attributes\Internal;

/**
 * REC-DLQ-REDRIVE. Default dry-run. --apply transitions named dead identities only.
 */
#[Internal]
final class RedriveCommand extends Command
{
    protected $signature = 'chatom:webhooks:redrive
        {--identity=* : event_id|destination_revision}
        {--actor=operator : Operator actor identifier}
        {--apply : Transition dead attempts; omit for dry-run}';

    protected $description = 'Dry-run or redrive named dead delivery attempts';

    public function handle(DlqRedrive $redrive): int
    {
        $identities = array_values(array_filter(
            array_map(static fn (mixed $id): string => (string) $id, $this->option('identity')),
            static fn (string $id): bool => $id !== '',
        ));
        $actor = ActorRef::of(type: 'operator', id: (string) $this->option('actor'));
        $payload = $this->option('apply')
            ? $redrive->apply(identities: $identities, actor: $actor)
            : $redrive->dryRun(identities: $identities, actor: $actor);

        $this->line(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        $refused = false;

        foreach ($payload['rows'] as $row) {
            if (($row['outcome'] ?? null) === 'refused' || ($row['eligible'] ?? true) === false) {
                $refused = isset($row['outcome']);
            }
        }

        return $this->option('apply') && $refused ? self::FAILURE : self::SUCCESS;
    }
}
