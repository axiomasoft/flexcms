<?php

declare(strict_types=1);

namespace AzGuard\Directories\Internal;

use AzGuard\Contracts\Subjects\SubjectDirectory;
use AzGuard\Contracts\Tenancy\BatchesTenantMembership;
use AzGuard\Contracts\Tenancy\TenantMembership;
use AzGuard\Directories\LookupContext;
use AzGuard\Directories\SubjectOption;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Support\ModelKey;
use AzGuard\Tenancy\TenantMode;
use Illuminate\Container\Container as LaravelContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;

/**
 * Default subject directory over the models a panel declares with `for(model:)`.
 *
 * It searches by key and by the columns a model lists in `azguardSearchColumns()`, and labels a subject with
 * `azguardLabel()` or its key. In a panel that requires tenancy and declares a `TenantMembership` adapter, both
 * `search()` and `describe()` restrict candidates to members of the active tenant using bounded paginated scanning.
 */
#[Internal]
final readonly class ModelSubjectDirectory implements SubjectDirectory
{
    public const int CHUNK = 200;

    public const int MAX_SCAN = 10000;

    /** @param list<class-string<Model>> $models */
    public function __construct(
        private array $models,
        private ?Container $container = null,
        private int $chunk = self::CHUNK,
        private int $maxScan = self::MAX_SCAN,
    ) {
        if ($chunk < 1 || $maxScan < 1) {
            throw new DefinitionException('A subject directory needs positive chunk and scan limits.');
        }
    }

    /**
     * @return list<SubjectOption>
     */
    public function search(string $term, LookupContext $lookup, int $limit, ?string $type = null): array
    {
        if ($limit < 1) {
            return [];
        }

        $membership = $this->membership($lookup);
        $options = [];
        $scanned = 0;

        foreach ($this->models as $model) {
            $alias = (new $model)->getMorphClass();
            $remaining = $limit - count($options);

            if ($remaining < 1) {
                break;
            }

            if ($type !== null && $type !== $alias) {
                continue;
            }
            $query = $model::query();
            ModelLookup::match($query, $term);
            $key = $query->getModel()->getQualifiedKeyName();
            $query->getQuery()->reorder()->orderBy($key);

            if ($membership === null) {
                $query->getQuery()->limit($remaining);

                foreach ($query->get() as $record) {
                    $options[] = new SubjectOption(SubjectRef::of($alias, ModelKey::of($record)), ModelLookup::label($record));
                }

                continue;
            }

            $chunk = max($this->chunk, $remaining);
            $after = null;

            while (count($options) < $limit && $scanned < $this->maxScan) {
                $batchSize = min($chunk, $this->maxScan - $scanned);
                $page = clone $query;

                if ($after !== null) {
                    $page->where($key, '>', $after);
                }
                $page->getQuery()->limit($batchSize);
                $records = $page->get();

                if ($records->isEmpty()) {
                    break;
                }
                $scanned += $records->count();

                if ($membership instanceof BatchesTenantMembership) {
                    $subjects = [];
                    foreach ($records as $record) {
                        $subjects[] = SubjectRef::of($alias, ModelKey::of($record));
                    }
                    $allowed = $membership->members($subjects, $lookup->scope->tenant);
                    $index = 0;

                    foreach ($records as $record) {
                        $subject = $subjects[$index++];

                        if (($allowed[$subject->key()] ?? false) !== true) {
                            continue;
                        }
                        $options[] = new SubjectOption($subject, ModelLookup::label($record));

                        if (count($options) >= $limit) {
                            break 2;
                        }
                    }
                } else {
                    foreach ($records as $record) {
                        $subject = SubjectRef::of($alias, ModelKey::of($record));

                        if (! $membership->isMember($subject, $lookup->scope->tenant)) {
                            continue;
                        }
                        $options[] = new SubjectOption($subject, ModelLookup::label($record));

                        if (count($options) >= $limit) {
                            break 2;
                        }
                    }
                }

                if ($records->count() < $batchSize) {
                    break;
                }
                $after = $records->last()->getKey();
            }
        }

        return $options;
    }

    public function describe(SubjectRef $subject, LookupContext $lookup): ?SubjectOption
    {
        $membership = $this->membership($lookup);

        foreach ($this->models as $model) {
            if ((new $model)->getMorphClass() !== $subject->type()) {
                continue;
            }

            if ($membership !== null && ! $membership->isMember($subject, $lookup->scope->tenant)) {
                return null;
            }
            $record = ModelKey::find($model::query(), $subject->id());

            return $record === null ? null : new SubjectOption($subject, ModelLookup::label($record));
        }

        return null;
    }

    private function membership(LookupContext $lookup): ?TenantMembership
    {
        $policy = $lookup->panel->tenants();

        if ($policy->mode() !== TenantMode::Required || $lookup->scope->tenant->isGlobal() || $policy->membership() === null) {
            return null;
        }

        return DirectoryResolver::resolveTenantMembership(
            $lookup->panel,
            $this->container ?? LaravelContainer::getInstance(),
        );
    }
}
