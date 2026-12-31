<?php

declare(strict_types=1);

namespace Flex\Outbox\Schema;

/**
 * Generates PostgreSQL 17+ ownership transfers, PUBLIC revocations, least-privilege
 * EXECUTE grants (including `consumer_diagnostics_v1()` for `/ready` runtime roles),
 * and optional utility read-only grants (Bug #15, S07, S17-4).
 */
final readonly class GrantDdlBuilder
{
    /** @var list<string> */
    private const array TABLES = [
        'events',
        'deliveries',
        'consumer_stream_cursors',
        'worker_leases',
        'carrier_outbox',
        'carrier_inbox',
        'integration_intents',
        'carrier_audit',
        'effects',
    ];

    /** @var list<string> */
    private const array PUBLISHER_ROUTINES = [
        'publish_event_v1(uuid,text,text,text,text,bigint,uuid,uuid,text,text,text,uuid,uuid,bigint,jsonb,varchar,varchar,uuid,uuid,timestamptz,jsonb,text[],integer)',
        'enqueue_outbox_v1(uuid,text,text,text,text,bigint,uuid,uuid,text,text,text,uuid,uuid,bigint,jsonb,varchar,varchar,uuid,uuid,timestamptz,jsonb,integer)',
        'enqueue_intent_v1(uuid,uuid,uuid,text,varchar,uuid,varchar,jsonb,timestamptz,uuid)',
        'allocate_effect_v1(uuid,uuid,uuid,text,varchar,uuid,varchar,text)',
        'finalize_effect_cas_v1(uuid,uuid,text,uuid,text,boolean,smallint,jsonb,text)',
    ];

    /** @var list<string> */
    private const array WORKER_ROUTINES = [
        'append_event_v1(uuid,text[])',
        'appendevt(uuid,text[])',
        'enqueue_deliveries_v1(timestamptz,uuid,text[])',
        'acquire_worker_lease_v1(text,text,integer)',
        'renew_worker_lease_v1(text,text,bigint,integer)',
        'release_worker_lease_v1(text,text,bigint)',
        'verify_worker_lease_v1(text,bigint)',
        'claim_deliveries_v1(text,text,integer,integer,text,bigint)',
        'ack_delivery_v1(timestamptz,uuid,uuid,text,bigint)',
        'ackdelivery(timestamptz,uuid,uuid,text,bigint)',
        'release_delivery_v1(timestamptz,uuid,uuid,integer,integer,text,bigint)',
        'releasedelivery(timestamptz,uuid,uuid,integer,integer,text,bigint)',
        'fail_delivery_v1(timestamptz,uuid,uuid,integer,text,text,text,bigint)',
        'faildelivery(timestamptz,uuid,uuid,integer,text,text,text,bigint)',
        'consumer_diagnostics_v1()',
        'sweep_unpublished_events_v1(integer,integer)',
        'mark_event_published_v1(timestamptz,uuid)',
        'expire_submitting_intents_v1(integer)',
        'claim_intents_v1(text,integer,integer)',
        'transition_intent_v1(uuid,text,uuid,bigint,text,boolean,jsonb,text,text,integer)',
        'allocate_effect_v1(uuid,uuid,uuid,text,varchar,uuid,varchar,text)',
        'finalize_effect_cas_v1(uuid,uuid,text,uuid,text,boolean,smallint,jsonb,text)',
    ];

    /** @var list<string> */
    private const array OPERATOR_ROUTINES = [
        'consumer_diagnostics_v1()',
        'replay_dlq_v1(uuid[],uuid,text)',
    ];

    /** @var list<string> */
    private const array READINESS_ROUTINES = [
        'consumer_diagnostics_v1()',
    ];

    public function buildOwnershipAndGrantsSql(OutboxSchemaConfig $config, OutboxRoleMap $roleMap): string
    {
        $qSchema = $config->quotedSchema();
        $lines = [];
        $lines[] = "REVOKE ALL ON SCHEMA {$qSchema} FROM PUBLIC;";
        $lines[] = "REVOKE ALL ON ALL TABLES IN SCHEMA {$qSchema} FROM PUBLIC;";
        $lines[] = "REVOKE ALL ON ALL SEQUENCES IN SCHEMA {$qSchema} FROM PUBLIC;";

        if ($roleMap->ownerRole !== null) {
            $qOwner = OutboxSchemaConfig::quoteIdentifier($roleMap->ownerRole);
            $lines[] = "ALTER SCHEMA {$qSchema} OWNER TO {$qOwner};";
            foreach (self::TABLES as $tbl) {
                $lines[] = "ALTER TABLE {$qSchema}.{$tbl} OWNER TO {$qOwner};";
            }
        }

        $readinessRoles = $roleMap->effectiveReadinessRoles();
        $routineRoles = array_values(array_unique(array_merge(
            $roleMap->publisherRoles,
            $roleMap->workerRoles,
            $roleMap->operatorRoles,
            $readinessRoles,
        )));

        $revokeFrom = implode(', ', array_merge(['PUBLIC'], array_map(OutboxSchemaConfig::quoteIdentifier(...), $routineRoles)));
        $allRoutines = array_values(array_unique(array_merge(
            self::PUBLISHER_ROUTINES,
            self::WORKER_ROUTINES,
            self::OPERATOR_ROUTINES,
            self::READINESS_ROUTINES,
        )));

        foreach ($allRoutines as $sig) {
            if ($roleMap->ownerRole !== null) {
                $qOwner = OutboxSchemaConfig::quoteIdentifier($roleMap->ownerRole);
                $lines[] = "ALTER FUNCTION {$qSchema}.{$sig} OWNER TO {$qOwner};";
            }
            $lines[] = "REVOKE ALL ON FUNCTION {$qSchema}.{$sig} FROM {$revokeFrom};";
        }

        $allUsageRoles = array_values(array_unique(array_filter(
            array_merge(
                $routineRoles,
                $roleMap->maintenanceRole !== null ? [$roleMap->maintenanceRole] : [],
                $roleMap->migratorRole !== null ? [$roleMap->migratorRole] : [],
            ),
            static fn (string $role): bool => $role !== '',
        )));

        if ($allUsageRoles !== []) {
            $roleList = implode(', ', array_map(OutboxSchemaConfig::quoteIdentifier(...), $allUsageRoles));
            $lines[] = "GRANT USAGE ON SCHEMA {$qSchema} TO {$roleList};";
        }

        foreach ([
            [$roleMap->publisherRoles, self::PUBLISHER_ROUTINES],
            [$roleMap->workerRoles, self::WORKER_ROUTINES],
            [$roleMap->operatorRoles, self::OPERATOR_ROUTINES],
            [$readinessRoles, self::READINESS_ROUTINES],
        ] as [$roles, $routines]) {
            if ($roles === []) {
                continue;
            }
            $execList = implode(', ', array_map(OutboxSchemaConfig::quoteIdentifier(...), array_values(array_unique($roles))));
            foreach ($routines as $sig) {
                $lines[] = "GRANT EXECUTE ON FUNCTION {$qSchema}.{$sig} TO {$execList};";
            }
        }

        if ($roleMap->utilityReadRoles !== []) {
            $utilList = implode(', ', array_map(OutboxSchemaConfig::quoteIdentifier(...), array_values(array_unique($roleMap->utilityReadRoles))));
            $lines[] = "GRANT USAGE ON SCHEMA {$qSchema} TO {$utilList};";
            $lines[] = "GRANT SELECT ON ALL TABLES IN SCHEMA {$qSchema} TO {$utilList};";
            $lines[] = "GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA {$qSchema} TO {$utilList};";

            $defRoles = array_values(array_unique(array_filter(
                [
                    $roleMap->ownerRole,
                    $roleMap->migratorRole,
                    $roleMap->maintenanceRole,
                ],
                static fn (?string $role): bool => $role !== null && $role !== '',
            )));
            foreach ($defRoles as $defRole) {
                $qDef = OutboxSchemaConfig::quoteIdentifier($defRole);
                $lines[] = "ALTER DEFAULT PRIVILEGES FOR ROLE {$qDef} IN SCHEMA {$qSchema} GRANT SELECT ON TABLES TO {$utilList};";
                $lines[] = "ALTER DEFAULT PRIVILEGES FOR ROLE {$qDef} IN SCHEMA {$qSchema} GRANT USAGE, SELECT ON SEQUENCES TO {$utilList};";
            }
        }

        return implode("\n", $lines)."\n";
    }
}
