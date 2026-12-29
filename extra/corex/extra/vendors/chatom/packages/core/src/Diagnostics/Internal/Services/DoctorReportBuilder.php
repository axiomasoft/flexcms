<?php

declare(strict_types=1);

namespace Chatom\Diagnostics\Internal\Services;

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Internal\Settings\OperationRecorders;
use Chatom\Diagnostics\Contracts\ConnectionIndependentHealthCheck;
use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Diagnostics\Data\DoctorReport;
use Chatom\Diagnostics\Enums\Severity;
use Chatom\Http\Internal\Routing\HttpRouteCacheDoctor;
use Chatom\Outbox\Internal\RelayDoctor;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Internal\Console\MigrationJournal;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\SchemaDoctor;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Telemetry\Enums\ProjectionCode;
use Chatom\Telemetry\Signals;
use DateTimeImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use LogicException;
use Packman\Attributes\Internal;
use Throwable;

/**
 * Builds the `chatom:doctor` report for one space: configuration, connection, schema, indexes, member-count drift,
 * scheduled maintenance, then every plugin health check. Reads only; findings never carry secrets or row ids.
 */
#[Internal]
final readonly class DoctorReportBuilder
{
    public function __construct(
        private SpaceTransactions $transactions,
        private SpaceRegistry $spaces,
        private RuntimeDefinitions $definitions,
        private CompiledSchema $compiledSchema,
        private Signals $signals,
        private OperationRecorders $recorders,
        private DatabaseManager $database,
        private SchemaDoctor $schemaDoctor,
        private MigrationJournal $journal,
    ) {}

    public function build(?string $spaceId = null): DoctorReport
    {
        $space = $this->spaces->get($spaceId ?? 'default');
        $findings = [];
        $slices = [];

        foreach ([
            'DOC-CONFIG' => $this->configSlice(...),
            'DOC-CONNECT' => $this->connectSlice(...),
        ] as $code => $slice) {
            [$sliceFindings, $payload] = $slice($space);
            $findings = [...$findings, ...$sliceFindings];
            $slices[$code] = $payload;
        }

        $connectionFailed = false;

        foreach ($findings as $finding) {
            if ($finding->code === 'DOC-CONNECT-001') {
                $connectionFailed = true;

                break;
            }
        }

        foreach ([
            'DOC-SCHEMA' => $this->schemaSlice(...),
            'DOC-INDEX' => $this->indexSlice(...),
            'DOC-DRIFT' => $this->driftSlice(...),
            'DOC-WORKER' => $this->workerSlice(...),
            'DOC-RELAY' => resolve(RelayDoctor::class)->slice(...),
            'DOC-PUSH' => static fn (Space $space): array => resolve(PushReadiness::class)->slice($space),
        ] as $code => $slice) {
            if ($connectionFailed && $code !== 'DOC-WORKER') {
                $slices[$code] = ['status' => 'skipped_connection_failed'];

                continue;
            }
            [$sliceFindings, $payload] = $slice($space);
            $findings = [...$findings, ...$sliceFindings];
            $slices[$code] = $payload;
        }
        foreach (resolve(PluginContributions::class)->healthChecks() as $contributor) {
            $code = $contributor->code();

            if ($connectionFailed && ! $contributor instanceof ConnectionIndependentHealthCheck && (! $contributor instanceof PackmanHealthCheckAdapter || ! $contributor->runsWithoutConnection())) {
                $slices[$code] = ['status' => 'skipped_connection_failed'];

                continue;
            }
            [$extraFindings, $payload] = $contributor->slice($space);
            $findings = [...$findings, ...$extraFindings];

            if (array_key_exists($code, $slices)) {
                throw new LogicException('HEALTH_CHECK_KEY_DUPLICATE: '.$code);
            }
            $slices[$code] = $payload;
        }
        $ok = array_all($findings, fn (DoctorFinding $finding): bool => $finding->severity !== Severity::Error);

        return new DoctorReport(
            ok: $ok,
            findings: $findings,
            slices: $slices,
            space: $space->getId(),
            generatedAt: (new DateTimeImmutable)->format('c'),
        );
    }

    /**
     * @return array{0: list<DoctorFinding>, 1: array<string, mixed>}
     */
    private function configSlice(Space $space): array
    {
        $findings = array_map(
            DoctorFinding::fromCapability(...),
            ConfigurationDiagnostics::collect($this->definitions),
        );
        $findings = [...$findings, ...HttpRouteCacheDoctor::findings(resolve(Router::class), $this->definitions)];

        $signalClass = $this->recorders->signalRecorder;
        $auditClass = $this->recorders->auditRecorder;

        if ($signalClass !== '' && ! class_exists($signalClass)) {
            $findings[] = new DoctorFinding(
                code: 'DOC-CONFIG-001',
                severity: Severity::Error,
                slice: 'DOC-CONFIG',
                message: 'Configured signal recorder class is missing.',
                remediation: 'Set chatom.operations.signal_recorder to an existing FQCN.',
            );
        }

        if ($auditClass !== '' && ! class_exists($auditClass)) {
            $findings[] = new DoctorFinding(
                code: 'DOC-CONFIG-002',
                severity: Severity::Error,
                slice: 'DOC-CONFIG',
                message: 'Configured audit recorder class is missing.',
                remediation: 'Set chatom.operations.audit_recorder to an existing FQCN.',
            );
        }

        // The tenant the report was taken in: a maintenance command runs in the current context only.
        return [$findings, ['capability_rows' => count($findings), 'space' => $space->getId(), 'tenant' => resolve(TenantContext::class)->current()?->value]];
    }

    /**
     * @return array{0: list<DoctorFinding>, 1: array<string, mixed>}
     */
    private function connectSlice(Space $space): array
    {
        $findings = [];
        $name = $space->connectionName();
        $default = $this->database->getDefaultConnection();

        try {
            $this->transactions->connection($space->spaceId())->select('select 1 as ok');
        } catch (Throwable) {
            $findings[] = new DoctorFinding(
                code: 'DOC-CONNECT-001',
                severity: Severity::Error,
                slice: 'DOC-CONNECT',
                message: "The database connection [{$name}] of space [{$space->getId()}] does not answer.",
                remediation: 'Check that the connection is declared in config/database.php and the database is reachable.',
            );
        }

        return [$findings, ['connection' => $name, 'default' => $default]];
    }

    /**
     * @return array{0: list<DoctorFinding>, 1: array<string, mixed>}
     */
    private function schemaSlice(Space $space): array
    {
        $schemaSpace = $this->compiledSchema->space($space->aliasOfId() ?? $space->getId());

        if (! $schemaSpace instanceof SchemaSpace) {
            return [[], ['expected' => [], 'missing' => []]];
        }

        $expected = [];
        $missing = [];
        $findings = [];
        $unverified = [];

        foreach ($this->schemaDoctor->inspect($schemaSpace->id, $this->journal->ran()) as $finding) {
            if ($finding->kind === 'missing-table') {
                $missing[] = $finding->table;
            }

            if ($finding->unverified()) {
                $what = substr($finding->kind, 0, -strlen('-definition-unverified'));
                $unverified[$what] = ($unverified[$what] ?? 0) + 1;

                continue;
            }

            $findings[] = new DoctorFinding(
                code: 'schema.'.$finding->kind,
                severity: Severity::Error,
                slice: 'DOC-SCHEMA',
                message: $finding->line(),
                remediation: 'Run chatom:schema:status, then chatom:schema:repair after fixing the objects by hand.',
            );
        }

        if ($unverified !== []) {
            $findings[] = $this->unverifiedSummary($schemaSpace->id, $unverified);
        }

        foreach ($this->compiledSchema->applicable[$schemaSpace->id] ?? [] as $component) {
            foreach ($this->compiledSchema->components[$component]['tables'] as $logical) {
                $expected[] = $schemaSpace->table($logical);
            }
        }

        return [$findings, ['expected' => $expected, 'missing' => $missing]];
    }

    /**
     * @return array{0: list<DoctorFinding>, 1: array<string, mixed>}
     */
    private function indexSlice(Space $space): array
    {
        $schema = $this->transactions->schema($space->spaceId());
        $findings = [];
        $missing = [];

        foreach ([
            ['table' => $space->table('members'), 'columns' => ['channel_id', 'id'], 'name' => null, 'query' => 'member roster'],
            ['table' => $space->table('messages'), 'columns' => ['channel_id', 'position'], 'name' => null, 'query' => 'message history'],
        ] as $index) {
            // A missing table is a schema finding already; the index check only covers tables that exist.
            if (! $schema->hasTable($index['table'])) {
                continue;
            }

            if ($this->hasIndex(schema: $schema, table: $index['table'], columns: $index['columns'], name: $index['name'])) {
                continue;
            }

            $missing[] = $index['query'];
            $findings[] = new DoctorFinding(
                code: 'DOC-INDEX-001',
                severity: Severity::Error,
                slice: 'DOC-INDEX',
                message: "The index that serves the {$index['query']} query on [{$index['table']}] is missing.",
                remediation: 'Run chatom:schema:status to find the step that creates it, then migrate.',
            );
        }

        return [$findings, ['missing_queries' => $missing]];
    }

    /**
     * @return array{0: list<DoctorFinding>, 1: array<string, mixed>}
     */
    private function driftSlice(Space $space): array
    {
        $connection = $this->transactions->connection($space->spaceId());
        $schema = $connection->getSchemaBuilder();
        $channels = $space->table('channels');
        $members = $space->table('members');

        if (! $schema->hasTable($channels) || ! $schema->hasTable($members)) {
            return [[], ['projection' => ProjectionCode::MemberCount->value, 'drifted_channels' => 0]];
        }

        try {
            $seatCounts = $connection->table($members)
                ->select('channel_id')
                ->selectRaw('count(*) as seats')
                ->whereNull('left_at')
                ->groupBy('channel_id');

            $drifted = $connection->table($channels, 'c')
                ->leftJoinSub($seatCounts, 's', 's.channel_id', '=', 'c.id')
                ->whereRaw('coalesce(s.seats, 0) <> c.member_count')
                ->count();
        } catch (QueryException) {
            return [[new DoctorFinding(
                code: 'DOC-DRIFT-010',
                severity: Severity::Warning,
                slice: 'DOC-DRIFT',
                message: 'The member counts could not be checked: the members table could not be read.',
                remediation: 'Run chatom:schema:doctor for this space and fix the members table.',
            )], ['projection' => ProjectionCode::MemberCount->value, 'drifted_channels' => 0]];
        }

        if ($drifted > 0) {
            $this->signals->drift(ProjectionCode::MemberCount);
        }

        $findings = $drifted > 0
            ? [new DoctorFinding(
                code: 'DOC-DRIFT-001',
                severity: Severity::Warning,
                slice: 'DOC-DRIFT',
                message: "The stored member count of {$drifted} channel(s) differs from their active members.",
                remediation: "Check the channels with `php artisan chatom:repair PRJ-MEMBER-COUNT --space={$space->getId()} --id=<channel id>` and apply the printed command.",
            )]
            : [];

        return [$findings, [
            'projection' => ProjectionCode::MemberCount->value,
            'drifted_channels' => $drifted,
            'status' => $drifted > 0 ? 'drift' : 'ok',
        ]];
    }

    /**
     * @return array{0: list<DoctorFinding>, 1: array<string, mixed>}
     */
    private function workerSlice(Space $space): array
    {
        $scheduled = false;

        if (app()->bound(Schedule::class)) {
            foreach (resolve(Schedule::class)->events() as $event) {
                $scheduled = $scheduled || str_contains($event->command ?? $event->description ?? '', 'chatom:prune');
            }
        }

        $findings = $scheduled ? [] : [new DoctorFinding(
            code: 'DOC-WORKER-010',
            severity: Severity::Info,
            slice: 'DOC-WORKER',
            message: 'chatom:prune is not scheduled, so dispatched outbox rows and finished deliveries are never removed.',
            remediation: 'Schedule it daily: Schedule::command(\'chatom:prune\')->daily().',
        )];

        return [$findings, [
            'scheduled' => $scheduled ? ['chatom:prune'] : [],
            'space' => $space->getId(),
        ]];
    }

    /**
     * Columns, indexes and foreign keys whose exact definition the database cannot report (SQLite does not keep
     * varchar lengths, for example) are listed by `chatom:schema:doctor`; the operator doctor counts them in one line.
     *
     * @param  array<string, int>  $counts  object kind (column, index, foreign-key, object) => count
     */
    private function unverifiedSummary(string $space, array $counts): DoctorFinding
    {
        $parts = [];

        foreach ($counts as $kind => $count) {
            $parts[] = $count.' '.Str::plural(str_replace('-', ' ', $kind), $count);
        }

        return new DoctorFinding(
            code: 'schema.definitions-unverified',
            severity: Severity::Info,
            slice: 'DOC-SCHEMA',
            message: 'The database does not report the exact definition of '.implode(', ', $parts).'; their presence is checked, their details are not.',
            remediation: "Expected on SQLite. List them with `php artisan chatom:schema:doctor --space={$space}`.",
        );
    }

    /**
     * @param  list<string>  $columns
     */
    private function hasIndex(SchemaBuilder $schema, string $table, array $columns, ?string $name): bool
    {
        foreach ($schema->getIndexes($table) as $index) {
            $indexName = $index['name'];
            $indexColumns = $index['columns'];

            if ($name !== null && $indexName === $name) {
                return true;
            }

            if ($indexColumns === $columns) {
                return true;
            }

            if (array_slice($indexColumns, 0, count($columns)) === $columns) {
                return true;
            }
        }

        return false;
    }
}
