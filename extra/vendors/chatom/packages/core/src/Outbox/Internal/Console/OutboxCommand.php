<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal\Console;

use Chatom\Actors\Data\ActorRef;
use Chatom\Outbox\Data\DeliveryId;
use Chatom\Outbox\Internal\DeliveryOperator;
use Chatom\Outbox\Internal\DeliveryRowStatus;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Telemetry\Signals;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Packman\Attributes\Internal;
use Throwable;

/**
 * One outbox command family. `status` is read-only. `redrive` is a dry-run until `--apply`,
 * and apply requires explicit stable delivery ids.
 *
 * @phpstan-import-type StatusRow from OutboxStatus
 * @phpstan-import-type RedriveRow from OutboxStatus
 * @phpstan-import-type MissingRow from OutboxStatus
 *
 * @phpstan-type Report array{action: string, space: string, apply: bool, writes: bool, rows: list<StatusRow|RedriveRow>}
 * @phpstan-type PublicRow array{delivery_id: string, event_id: ?string, consumer: string, destination_hash: string, attempt: int, status: string, lease: string, error_code: ?string, safe_action: string, handler_version: int, scope_stale: bool, outcome?: string, eligible?: bool, reason?: ?string}|MissingRow
 */
#[Internal]
final class OutboxCommand extends Command
{
    protected $signature = 'chatom:outbox
        {action : status or redrive}
        {--space=default : Space id}
        {--consumer= : Delivery consumer key}
        {--status= : pending, leased, succeeded, cancelled or dead}
        {--limit=100 : Row cap, at most 500}
        {--json : Print JSON}
        {--id=* : Stable delivery ids, required for redrive}
        {--apply : Write the redrive; omit for a dry-run}
        {--actor=operator : Operator actor-ref id}
        {--reason=OPERATOR_REDRIVE : Audit reason}';

    protected $description = 'Inspect delivery state or redrive explicit dead deliveries';

    public function handle(OutboxStatus $status, DeliveryOperator $operator, Signals $signals, SpaceRegistry $spaces): int
    {
        $action = $this->argument('action');

        if (! in_array($action, ['status', 'redrive'], true)) {
            $this->components->error('Action must be status or redrive.');

            return self::INVALID;
        }
        $apply = $this->option('apply') === true;

        if ($action === 'status' && $apply) {
            $this->components->error('status is read-only. Omit --apply.');

            return self::INVALID;
        }
        $space = $this->space($spaces);

        if (! $space instanceof SpaceId) {
            return self::INVALID;
        }
        $consumer = $this->consumer();

        if ($consumer === false) {
            return self::INVALID;
        }
        $filter = $this->statusFilter();

        if ($filter === false) {
            return self::INVALID;
        }
        $limit = $this->limit();

        if ($limit === null) {
            return self::INVALID;
        }
        $ids = $this->ids();

        if ($ids === false) {
            return self::INVALID;
        }

        if ($action === 'redrive' && $ids === []) {
            $this->components->error('redrive requires explicit stable delivery ids (--id).');

            return self::INVALID;
        }
        $reason = $this->option('reason');

        if (! is_string($reason) || preg_match('/^[a-zA-Z0-9_.:-]{1,128}$/D', $reason) !== 1) {
            $this->components->error('Reason must be a short diagnostic token.');

            return self::INVALID;
        }

        try {
            $actor = ActorRef::of(type: 'operator', id: (string) $this->option('actor'));
        } catch (Throwable) {
            $this->components->error('Actor-ref id is invalid.');

            return self::INVALID;
        }
        $writes = false;

        if ($action === 'status') {
            $rows = $status->inspect($space, $consumer, $filter, $limit, $ids);
        } else {
            $rows = $status->plan($space, $ids, $consumer, $filter, $limit);

            foreach ($rows as $index => $row) {
                if (! $apply || $row['eligible'] !== true) {
                    continue;
                }

                try {
                    $applied = $operator->redrive(
                        $space,
                        DeliveryId::from($row['delivery_id']),
                        $row['handler_version'],
                        $actor,
                        $reason,
                    );
                } catch (LogicException $exception) {
                    $row['outcome'] = 'refused';
                    $row['eligible'] = false;
                    $row['reason'] = $exception->getMessage();
                    $applied = false;
                }

                if ($applied) {
                    $writes = true;
                    $row['outcome'] = 'applied';
                    $row['status'] = DeliveryRowStatus::Pending->value;
                    $row['attempt'] = 0;
                    $row['lease'] = 'none';
                    $row['safe_action'] = 'wait';
                } elseif ($row['outcome'] === 'eligible') {
                    $row['outcome'] = 'refused';
                    $row['eligible'] = false;
                    $row['reason'] = 'not_applied';
                }
                $rows[$index] = $row;
            }
        }
        $report = [
            'action' => $action,
            'space' => $space->value,
            'apply' => $apply,
            'writes' => $writes,
            'rows' => $rows,
        ];
        $this->observe($signals, $report, $apply);
        $public = $this->publish($report);

        if ($this->option('json') === true) {
            $this->line(json_encode($public, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        $this->line($public['action'].' space='.$public['space'].' writes='.($public['writes'] ? 'true' : 'false'));

        foreach ($public['rows'] as $row) {
            $this->line(implode(' ', [
                $row['delivery_id'],
                $row['status'] ?? '-',
                $row['lease'] ?? '-',
                $row['safe_action'],
                $row['error_code'] ?? '-',
            ]));
        }

        return self::SUCCESS;
    }

    private function space(SpaceRegistry $spaces): ?SpaceId
    {
        $raw = $this->option('space');

        try {
            $space = SpaceId::from(is_string($raw) && $raw !== '' ? $raw : 'default');
            $spaces->get($space->value);
        } catch (Throwable) {
            $this->components->error('Space id is invalid.');

            return null;
        }

        return $space;
    }

    private function consumer(): string|false|null
    {
        $consumer = $this->option('consumer');

        if (! is_string($consumer) || $consumer === '') {
            return null;
        }

        if (preg_match('/^[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)+$/D', $consumer) !== 1) {
            $this->components->error('Consumer key is invalid.');

            return false;
        }

        return $consumer;
    }

    private function statusFilter(): string|false|null
    {
        $status = $this->option('status');

        if (! is_string($status) || $status === '') {
            return null;
        }

        if (! in_array($status, DeliveryRowStatus::values(DeliveryRowStatus::Pending, DeliveryRowStatus::Leased, DeliveryRowStatus::Succeeded, DeliveryRowStatus::Cancelled, DeliveryRowStatus::Dead), true)) {
            $this->components->error('Status filter is invalid.');

            return false;
        }

        return $status;
    }

    private function limit(): ?int
    {
        $limit = $this->option('limit');

        if ($limit === null || $limit === '') {
            return 100;
        }

        if (! is_numeric($limit) || (int) $limit < 1) {
            $this->components->error('Limit must be a positive integer.');

            return null;
        }

        return min((int) $limit, OutboxStatus::LIMIT_CAP);
    }

    /** @return list<string>|false */
    private function ids(): array|false
    {
        $raw = $this->option('id');
        $ids = [];

        foreach ($raw as $id) {
            if (! is_string($id) || $id === '' || isset($ids[$id])) {
                continue;
            }

            try {
                DeliveryId::from($id);
            } catch (InvalidArgumentException) {
                $this->components->error('Delivery id is invalid.');

                return false;
            }
            $ids[$id] = $id;
        }
        $list = array_values($ids);

        if (count($list) > OutboxStatus::LIMIT_CAP) {
            $this->components->error('Too many delivery ids.');

            return false;
        }

        return $list;
    }

    /** @param  Report  $report */
    private function observe(Signals $signals, array $report, bool $apply): void
    {
        $correlation = (string) Str::uuid7();
        $signals->operation(
            id: $correlation,
            correlation: $correlation,
            space: $report['space'],
            operation: 'outbox.'.$report['action'],
            plugin: 'core',
            actorKind: 'operator',
            phase: $apply ? 'apply' : 'inspect',
            outcome: $report['writes'] === true ? 'created' : 'unchanged',
            duration: 0,
            retry: 0,
            receipt: $apply ? 'redrive' : ($report['action'] === 'status' ? 'status' : 'dry-run'),
        );

        if ($report['action'] !== 'redrive') {
            return;
        }

        foreach ($report['rows'] as $row) {
            if (! isset($row['destination_key'])) {
                continue;
            }
            $signals->deliveryState(
                event: $row['event_id'],
                deliveryId: $row['delivery_id'],
                consumer: $row['consumer'],
                destinationKey: $row['destination_key'],
                attempt: $row['attempt'],
                status: $row['status'],
                lease: $row['lease'],
                latency: 0,
                errorCode: $row['error_code'],
            );
        }
    }

    /**
     * @param  Report  $report
     * @return array{action: string, space: string, apply: bool, writes: bool, rows: list<PublicRow>}
     */
    private function publish(array $report): array
    {
        $report['rows'] = array_map(/** @param StatusRow|RedriveRow $row */ static function (array $row): array {
            unset($row['destination_key'], $row['redrive_expired']);

            return $row;
        }, $report['rows']);

        return $report;
    }
}
