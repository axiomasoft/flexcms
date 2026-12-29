<?php

declare(strict_types=1);

namespace Chatom\Poll\Diagnostics\Internal;

use Chatom\Diagnostics\Contracts\HealthCheck;
use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Diagnostics\Enums\Severity;
use Chatom\Poll\Internal\Support\StoredValue;
use Chatom\Schema\Contracts\SchemaSpaceResolver;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;
use Illuminate\Database\QueryException;
use Packman\Attributes\Internal;

/** Poll owns this check and reads its physical table once, independently of registered node count. */
#[Internal]
final readonly class StoredSourcesHealthCheck implements HealthCheck
{
    public function code(): string
    {
        return 'chatom.poll.stored-sources';
    }

    public function slice(Space $space): array
    {
        $connection = resolve(SpaceTransactions::class)->connection($space->spaceId());
        $table = resolve(SchemaSpaceResolver::class)->resolve($space->getId())->table('polls');

        try {
            $schema = $connection->getSchemaBuilder();

            if (! $schema->hasTable($table) || ! $schema->hasColumn($table, 'source_type')) {
                return [[], ['status' => 'skipped_schema_unavailable']];
            }
            $counts = $connection->table($table)->whereNotNull('source_type')
                ->selectRaw('source_type, count(*) as row_count')->groupBy('source_type')->pluck('row_count', 'source_type');
        } catch (QueryException) {
            return [[], ['status' => 'skipped_schema_unavailable']];
        }
        $invalid = 0;
        foreach ($counts as $type => $count) {
            if (preg_match('/^[a-z][a-z0-9_.:-]{0,63}$/D', (string) $type) !== 1) {
                $invalid += StoredValue::integer($count);
            }
        }
        $findings = $invalid === 0 ? [] : [new DoctorFinding(
            code: 'DOC-STORED-001', severity: Severity::Info, slice: $this->code(),
            message: "{$invalid} stored extension row(s) name their source by class name instead of a morph alias.",
            remediation: 'They still read as stored. Update their source_type to the morph alias of the model; chatom never rewrites it.',
        )];

        return [$findings, ['invalid_source_types' => $invalid, 'status' => $invalid > 0 ? 'invalid' : 'ok']];
    }
}
