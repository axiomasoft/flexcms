<?php

declare(strict_types=1);

namespace AzGuard\Authorization\Internal\Query;

use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Kernel\Decision\AccessPredicate;
use AzGuard\Kernel\Internal\Narrow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Packman\Attributes\Internal;
use ReflectionMethod;
use ReflectionNamedType;

/** Compiles exact descriptors as one AND group; never executes a resource query. */
#[Internal]
final class PredicateCompiler
{
    /** @var array<string, array<string, string>> Schema observations live only for this compilation. */
    private array $columns = [];

    /**
     * Validates and isolates the host query once, verifies correlated queries inside `$group`, and attaches `$group`
     * atomically without wrapping the host query in redundant constant predicates.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function attachGroup(Builder $query, QueryBuilder $group): Builder
    {
        $effective = $this->prepareHost($query);
        $this->assertCorrelatedQueries($group);
        $effective->getQuery()->addNestedWhereQuery($group);
        $query->setQuery($effective->getQuery());
        $query->setEagerLoads($effective->getEagerLoads());
        $query->withoutGlobalScopes();

        return $query;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function constrain(Builder $query, AccessPredicate $predicate): Builder
    {
        $predicate->assertBoolean();
        $effective = $this->prepareHost($query);
        // Build on a detached group: unsupported siblings and invalid identifiers
        // leave the host query untouched, including its bindings and structure.
        $group = $effective->getModel()->newModelQuery();
        $group->setQuery($effective->getQuery()->forNestedWhere());
        $this->compile($group, $predicate, $effective->getModel(), $this->columns);
        $this->assertCorrelatedQueries($group->getQuery());
        $effective->getQuery()->addNestedWhereQuery($group->getQuery());
        $query->setQuery($effective->getQuery());
        $query->setEagerLoads($effective->getEagerLoads());
        $query->withoutGlobalScopes();

        return $query;
    }

    /**
     * Freezes native global scopes on a clone, verifies host query root/unions/booleans/subqueries, and isolates
     * host conditions that may carry their own OR before any authority group is attached.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function prepareHost(Builder $query): Builder
    {
        // Freeze native scopes on a clone before inspecting the effective SQL.
        // Deferred scopes must not add an unfiltered UNION after this check.
        $effective = (clone $query)->applyScopes()->withoutGlobalScopes();

        if ($effective->getQuery()->from !== $effective->getModel()->getTable()) {
            throw new DefinitionException('Exact predicates require the model table as the query root.');
        }

        if ($effective->getQuery()->unions !== null && $effective->getQuery()->unions !== []) {
            throw new DefinitionException('Exact predicates cannot constrain every arm of a UNION query.');
        }
        foreach (self::wheres($effective->getQuery()) as $where) {
            if (! self::isConjunction(self::part($where, 'boolean'))) {
                throw new DefinitionException('Group host OR conditions before applying exact predicates.');
            }
        }
        $this->assertCorrelatedQueries($effective->getQuery());
        $this->isolateHostConditions($effective);

        return $effective;
    }

    /** Native relation constraints and deferred scopes have been merged by whereHas at this point. */
    private function assertCorrelatedQueries(QueryBuilder $query): void
    {
        foreach (self::wheres($query) as $where) {
            $nested = $where['query'] ?? null;

            if (! $nested instanceof QueryBuilder) {
                continue;
            }

            if (in_array(strtolower(self::part($where, 'type')), ['exists', 'notexists'], true)) {
                if ($nested->unions !== null && $nested->unions !== []) {
                    throw new DefinitionException('Exact relation predicates cannot constrain every arm of a UNION query.');
                }
                foreach (self::wheres($nested) as $constraint) {
                    $constant = strtolower(self::part($constraint, 'type')) === 'raw'
                        && in_array($constraint['sql'] ?? null, ['1 = 0', '1 = 1'], true);

                    if (! self::isConjunction(self::part($constraint, 'boolean'))
                        || (! $constant && $this->mayCarryOr($constraint))) {
                        throw new DefinitionException('Group native relation OR and raw conditions before applying exact predicates.');
                    }
                }
            }
            $this->assertCorrelatedQueries($nested);
        }
    }

    /**
     * Moves host conditions whose SQL can carry its own OR into one nested group, so AND-appended authority
     * never binds to only the last alternative of a raw predicate.
     *
     * @param  Builder<*>  $query
     */
    private function isolateHostConditions(Builder $query): void
    {
        $base = $query->getQuery();

        if (array_filter(self::wheres($base), $this->mayCarryOr(...)) === []) {
            return;
        }
        $host = clone $base;
        $base->wheres = [];
        $base->setBindings([], 'where');
        $base->addNestedWhereQuery($host);
    }

    /**
     * The where clauses of a query builder; Laravel declares them as an untyped array.
     *
     * @return list<array<string, mixed>>
     */
    private static function wheres(QueryBuilder $query): array
    {
        return Narrow::maps($query->wheres, 'where clauses');
    }

    /**
     * A string part of a where clause (`type`, `boolean`); a missing part is empty.
     *
     * @param  array<string, mixed>  $where
     */
    private static function part(array $where, string $name): string
    {
        return Narrow::string($where[$name] ?? '', 'where '.$name);
    }

    private static function isConjunction(string $boolean): bool
    {
        $normalized = preg_replace('/\s+/', ' ', strtolower(trim($boolean)));

        return is_string($normalized) && in_array($normalized, ['and', 'and not'], true);
    }

    /** @param array<string, mixed> $where */
    private function mayCarryOr(array $where): bool
    {
        if (is_string($where['type'] ?? null) && strtolower($where['type']) === 'raw') {
            return true;
        }

        if (array_any(['column', 'first', 'second', 'value'], fn (string $part): bool => ($where[$part] ?? null) instanceof Expression)) {
            return true;
        }

        $values = $where['values'] ?? null;

        return is_array($values) && array_any($values, static fn (mixed $value): bool => $value instanceof Expression);
    }

    /**
     * @param Builder<*> $query
     * @param  array<string, array<string, string>>  $columns
     */
    private function compile(Builder $query, AccessPredicate $predicate, Model $schemaModel, array &$columns): void
    {
        switch ($predicate->operation) {
            case 'pass':
                $query->getQuery()->whereRaw('1 = 1');

                break;
            case 'deny':
                $query->getQuery()->whereRaw('1 = 0');

                break;
            case 'all':
            case 'any':
                if ($predicate->operands === []) {
                    $query->getQuery()->whereRaw($predicate->operation === 'all' ? '1 = 1' : '1 = 0');

                    break;
                }
                // Always join the OR expression with AND to prior relation keys.
                $query->where(function (Builder $logical) use ($predicate, $schemaModel, &$columns): void {
                    foreach ($predicate->operands as $operand) {
                        $logical->where(function (Builder $nested) use ($operand, $schemaModel, &$columns): void {
                            $this->compile($nested, $operand, $schemaModel, $columns);
                        }, boolean: $predicate->operation === 'any' ? 'or' : 'and');
                    }
                });

                break;
            case 'not':
                $query->whereNot(function (Builder $nested) use ($predicate, $schemaModel, &$columns): void {
                    $this->compile($nested, $predicate->operands[0], $schemaModel, $columns);
                });

                break;
            case 'branch':
                $query->where(function (Builder $nested) use ($predicate, $schemaModel, &$columns): void {
                    $this->compile($nested, $predicate->operands[0], $schemaModel, $columns);
                });

                break;
            case 'exists':
                $path = (string) $predicate->identifier;
                $relatedModel = $this->relation($schemaModel, $path);
                $query->whereHas($path, function (Builder $related) use ($predicate, $relatedModel, &$columns): void {
                    $this->compile($related, $predicate->operands[0], $relatedModel, $columns);
                });

                break;
            case 'eq':
            case 'gte':
            case 'lt':
            case 'in':
            case 'is_null':
            case 'not_null':
                $this->comparison($query, $predicate, $schemaModel, $columns);

                break;
            default:
                throw new DefinitionException('An unsupported access predicate cannot be compiled exactly.');
        }
    }

    /**
     * @param Builder<*> $query
     * @param  array<string, array<string, string>>  $columns
     */
    private function comparison(Builder $query, AccessPredicate $predicate, Model $schemaModel, array &$columns): void
    {
        $model = $query->getModel();
        $rawColumn = (string) $predicate->identifier;
        $table = $model->getTable();

        $selfAlias = preg_match('/\Alaravel_reserved_[0-9]+\z/', $table) === 1
            && $query->getQuery()->from === $schemaModel->getTable().' as '.$table;

        if ($query->getQuery()->from !== $table && ! $selfAlias) {
            throw new DefinitionException('Exact predicates require the model table as the query root.');
        }
        $schemaTable = $schemaModel->getTable();
        $key = $schemaModel->getConnection()->getName().'|'.$schemaTable;

        $columns[$key] ??= PredicateSchemaCache::columnsFor($schemaModel);

        if (! array_key_exists($rawColumn, $columns[$key])) {
            $columns[$key] = PredicateSchemaCache::refreshFor($schemaModel);
        }

        if (! array_key_exists($rawColumn, $columns[$key])) {
            throw new DefinitionException('Unknown exact predicate column on the resource model.');
        }
        $columnType = $columns[$key][$rawColumn];
        $column = $model->qualifyColumn($rawColumn);
        $value = $predicate->values[0] ?? null;

        if ($predicate->operation === 'is_null' || ($predicate->operation === 'eq' && $value === null)) {
            $query->getQuery()->whereNull($column);

            return;
        }

        if ($predicate->operation === 'not_null') {
            $query->getQuery()->whereNotNull($column);

            return;
        }

        if ($predicate->operation === 'in') {
            $this->compileIn($query, $schemaModel->getConnection()->getDriverName(), $column, $columnType, $predicate->values);

            return;
        }

        if ($value === null) {
            throw new DefinitionException('Predicate value cannot be null for operator '.$predicate->operation.'.');
        }
        $value = self::coerceValue($value, $columnType);

        // Without the explicit NULL guard, NOT(column = value) would lose NULL rows.
        $query->getQuery()->whereNotNull($column);
        $query->where($column, match ($predicate->operation) {
            'eq' => '=', 'gte' => '>=', 'lt' => '<',
            default => throw new DefinitionException('Invalid exact comparison operator.'),
        }, $value);
    }

    /**
     * @param  Builder<*>  $query
     * @param  list<bool|int|float|string|null>  $rawValues
     */
    private function compileIn(Builder $query, string $driver, string $column, string $columnType, array $rawValues): void
    {
        $hasNull = in_array(null, $rawValues, true);
        $values = array_values(array_filter(
            $rawValues,
            static fn (bool|int|float|string|null $value): bool => $value !== null,
        ));

        if ($values === []) {
            if ($hasNull) {
                $query->getQuery()->whereNull($column);
            } else {
                $query->getQuery()->whereRaw('1 = 0');
            }

            return;
        }

        $values = array_map(
            static fn (bool|int|float|string $value): bool|int|float|string => self::coerceValue($value, $columnType),
            $values,
        );

        $pgArray = $driver === 'pgsql'
            ? $this->postgresAnyArray($values, $columnType)
            : null;

        $query->where(function (Builder $nested) use ($column, $values, $hasNull, $pgArray): void {
            $nestedQuery = $nested->getQuery()->whereNotNull($column);

            if ($pgArray !== null) {
                [$pgType, $literal] = $pgArray;
                $rhs = match ($pgType) {
                    'bigint' => new Expression('ANY(?::bigint[])'),
                    'uuid' => new Expression('ANY(?::uuid[])'),
                    'text' => new Expression('ANY(?::text[])'),
                };
                $nestedQuery->where($column, '=', $rhs)->addBinding($literal, 'where');
            } else {
                $nestedQuery->whereIn($column, $values);
            }

            if ($hasNull) {
                $nestedQuery->orWhereNull($column);
            }
        });
    }

    private static function coerceValue(bool|int|float|string $value, string $columnType): bool|int|float|string
    {
        $normalized = strtolower(trim($columnType));

        if ($normalized === 'tinyint') {
            if (is_bool($value)) {
                return $value ? 1 : 0;
            }

            return self::coerceInteger($value, $normalized);
        }

        if (in_array($normalized, ['int', 'integer', 'bigint', 'smallint', 'mediumint', 'int2', 'int4', 'int8', 'year'], true)) {
            return self::coerceInteger($value, $normalized);
        }

        if (in_array($normalized, ['bool', 'boolean'], true)) {
            return is_bool($value) ? $value : throw self::typeMismatch($value, $normalized);
        }

        if (in_array($normalized, ['decimal', 'numeric'], true)) {
            if (is_int($value) || (is_float($value) && is_finite($value))) {
                return $value;
            }

            if (is_string($value) && preg_match('/\A-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?\z/', $value) === 1) {
                return $value;
            }

            throw self::typeMismatch($value, $normalized);
        }

        if (in_array($normalized, ['float', 'double', 'real', 'float4', 'float8', 'double precision'], true)) {
            if (is_int($value) || (is_float($value) && is_finite($value))) {
                return $value;
            }

            if (is_string($value) && preg_match('/\A-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?\z/', $value) === 1) {
                $float = (float) $value;

                if (is_finite($float)) {
                    return $float;
                }
            }

            throw self::typeMismatch($value, $normalized);
        }

        if (in_array($normalized, ['varchar', 'character varying', 'char', 'character', 'bpchar', 'text', 'tinytext', 'mediumtext', 'longtext', 'citext', 'enum', 'set'], true)) {
            return is_string($value) ? $value : throw self::typeMismatch($value, $normalized);
        }

        if ($normalized === 'uuid') {
            return is_string($value) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $value) === 1
                ? $value
                : throw self::typeMismatch($value, $normalized);
        }

        if (in_array($normalized, [
            'date', 'datetime', 'timestamp', 'timestamptz', 'timestamp without time zone', 'timestamp with time zone',
            'time', 'timetz', 'json', 'jsonb', 'binary', 'varbinary', 'blob', 'tinyblob', 'mediumblob', 'longblob', 'bytea',
        ], true)) {
            return is_string($value) ? $value : throw self::typeMismatch($value, $normalized);
        }

        throw self::typeMismatch($value, $normalized);
    }

    private static function coerceInteger(bool|int|float|string $value, string $columnType): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value)
            && preg_match('/\A(?:0|-?[1-9][0-9]{0,18})\z/', $value) === 1
            && filter_var($value, FILTER_VALIDATE_INT) !== false) {
            return (int) $value;
        }

        throw self::typeMismatch($value, $columnType);
    }

    private static function typeMismatch(bool|int|float|string $value, string $columnType): DefinitionException
    {
        return new DefinitionException('Predicate value type '.get_debug_type($value).' does not match column type "'.$columnType.'".');
    }

    /**
     * @param  non-empty-list<bool|int|float|string>  $values
     * @return array{0: 'bigint'|'uuid'|'text', 1: string}|null
     */
    private function postgresAnyArray(array $values, string $columnType): ?array
    {
        if (in_array($columnType, ['int2', 'int4', 'int8', 'smallint', 'integer', 'bigint'], true)) {
            $integers = [];
            foreach ($values as $item) {
                if (is_int($item)) {
                    $integers[] = (string) $item;

                    continue;
                }

                if (is_string($item)
                    && preg_match('/\A(?:0|-?[1-9][0-9]{0,18})\z/', $item) === 1
                    && filter_var($item, FILTER_VALIDATE_INT) !== false) {
                    $integers[] = $item;

                    continue;
                }

                return null;
            }

            return ['bigint', '{'.implode(',', $integers).'}'];
        }

        if ($columnType === 'uuid') {
            if (! array_all($values, static fn (mixed $item): bool => is_string($item) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $item) === 1)) {
                return null;
            }

            /** @var non-empty-list<string> $values */
            return ['uuid', '{'.implode(',', array_map(strtolower(...), $values)).'}'];
        }

        // Fixed-width character types need native IN equality, which ignores trailing spaces.
        if (in_array($columnType, ['varchar', 'character varying', 'text'], true)) {
            if (! array_all($values, static fn (mixed $item): bool => is_string($item) && ! str_contains($item, "\0"))) {
                return null;
            }

            /** @var non-empty-list<string> $values */
            $quoted = array_map(
                static fn (string $item): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $item).'"',
                $values,
            );

            return ['text', '{'.implode(',', $quoted).'}'];
        }

        return null;
    }

    private function relation(Model $model, string $path): Model
    {
        foreach (explode('.', $path) as $name) {
            if (! method_exists($model, $name)) {
                throw new DefinitionException('Unknown exact predicate relation on the resource model.');
            }
            $method = new ReflectionMethod($model, $name);

            if (! $method->isPublic() || $method->isStatic() || $method->getNumberOfRequiredParameters() !== 0) {
                throw new DefinitionException('Exact predicates require a public relation method without required arguments.');
            }
            $return = $method->getReturnType();

            if (! $return instanceof ReflectionNamedType || ! is_a($return->getName(), Relation::class, true)) {
                throw new DefinitionException('Exact relation methods must declare an Eloquent Relation return type.');
            }
            $relation = Relation::noConstraints(static fn (): mixed => $method->invoke($model));

            if (! $relation instanceof Relation || $relation instanceof MorphTo) {
                throw new DefinitionException('Exact predicates require a concrete Eloquent relation.');
            }

            if ($relation->getRelated()->getConnection() !== $model->getConnection()) {
                throw new DefinitionException('Cross-connection exact relation predicates are unsupported.');
            }
            $model = $relation->getRelated();
        }

        return $model;
    }
}
