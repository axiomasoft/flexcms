<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Consumer;

use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use stdClass;
use Throwable;

/**
 * Reads zero-PII outbox queue lag and backlog diagnostics via `<schema>.consumer_diagnostics_v1()`.
 * Readiness probes stay healthy (`200`) under backlog/lag and fail (`503`) only on DB failure.
 */
final readonly class ConsumerDiagnosticsReader
{
    private const string IDENTIFIER_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\z/';

    public function __construct(private string $schema = 'integration')
    {
        if (preg_match(self::IDENTIFIER_PATTERN, $this->schema) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid diagnostics schema "%s".', $this->schema));
        }
    }

    public function read(ConnectionInterface $db): ConsumerDiagnostics
    {
        $qSchema = '"'.$this->schema.'"';

        try {
            $row = $db->selectOne(
                "SELECT unpublished_events_count,
                        pending_deliveries_count,
                        leased_deliveries_count,
                        dead_letter_deliveries_count,
                        pending_intents_count,
                        uncertain_intents_count,
                        oldest_pending_age_ms,
                        total_out_of_order_deferrals
                   FROM {$qSchema}.consumer_diagnostics_v1()",
                [],
                false,
            );
        } catch (Throwable) {
            return new ConsumerDiagnostics(databaseReachable: false);
        }

        if ($row === null) {
            return new ConsumerDiagnostics(databaseReachable: false);
        }

        $data = is_array($row) ? $row : ($row instanceof stdClass ? get_object_vars($row) : []);

        return new ConsumerDiagnostics(
            databaseReachable: true,
            unpublishedEventsCount: (int) ($data['unpublished_events_count'] ?? 0),
            pendingDeliveriesCount: (int) ($data['pending_deliveries_count'] ?? 0),
            leasedDeliveriesCount: (int) ($data['leased_deliveries_count'] ?? 0),
            deadLetterDeliveriesCount: (int) ($data['dead_letter_deliveries_count'] ?? 0),
            pendingIntentsCount: (int) ($data['pending_intents_count'] ?? 0),
            uncertainIntentsCount: (int) ($data['uncertain_intents_count'] ?? 0),
            oldestPendingAgeMs: (int) ($data['oldest_pending_age_ms'] ?? 0),
            totalOutOfOrderDeferrals: (int) ($data['total_out_of_order_deferrals'] ?? 0),
        );
    }
}
