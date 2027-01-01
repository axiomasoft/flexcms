<?php

declare(strict_types=1);

namespace AzGuard\Authorization\Internal;

use AzGuard\Authorization\Internal\Pipeline\AccessPipeline;
use AzGuard\Authorization\Internal\Pipeline\Stages\AuthorityStage;
use AzGuard\Authorization\Internal\Pipeline\Stages\PrepareStage;
use AzGuard\Authorization\Internal\Pipeline\Trace;
use AzGuard\Authorization\Visibility;
use AzGuard\Configuration\Internal\AzGuardConfig;
use AzGuard\Exceptions\Authorization\DecisionSetTooLargeException;
use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Exceptions\Definitions\ConflictingPanelException;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Decision;
use AzGuard\Kernel\Decision\DecisionSet;
use AzGuard\Kernel\Decision\Explanation;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\ActorRef;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\RoleKey;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Kernel\Permissions\PermissionSet;
use AzGuard\Panels\Internal\PanelResolver;
use AzGuard\Panels\Panel;
use AzGuard\Sources\Database\DatabaseSource;
use AzGuard\Tenancy\Internal\TenantMembershipRestriction;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;
use UnitEnum;

#[Internal]
final class Authorizer
{
    private const string RECURSIVE_DECISION = 'Recursive authorization of the same panel, subject, permission and scope.';

    private readonly RecursionGuard $recursion;

    private readonly SubjectQualifier $qualifier;

    private readonly DecisionTracePublisher $traces;

    public function __construct(
        private readonly PrepareStage $prepare,
        private readonly AccessPipeline $pipeline,
        AuthorityStage $authority,
        private readonly PanelResolver $resolver,
        private readonly BatchEvaluation $batch,
        TenantMembershipRestriction $membership,
        private readonly AzGuardConfig $config,
    ) {
        $this->recursion = new RecursionGuard;
        $this->qualifier = new SubjectQualifier($prepare, $authority, $batch, $membership, $this->recursion);
        $this->traces = new DecisionTracePublisher;
    }

    /** @internal Joint host work on the panel's authority connection.
     * @template T
     *
     * @param  Closure(Connection): T  $callback
     * @return T
     */
    public function withinAuthorityTransaction(Panel $panel, Closure $callback): mixed
    {
        $writer = $panel->writerSource();

        if (! $writer instanceof DatabaseSource) {
            throw InvalidConfigurationException::failing('authority_transaction', 'Joint authority work requires a DatabaseSource writer.');
        }

        return $writer->withinAuthorityTransaction($panel, $callback);
    }

    public function isSuperAdmin(Panel $panel, SubjectRef $subject, AccessScope $scope, ?Model $model = null, bool $primaryRequested = false): bool
    {
        return $this->qualifier->isSuperAdmin($panel, $subject, $scope, $model, $primaryRequested);
    }

    /** @return list<RoleKey> */
    public function roles(Panel $panel, SubjectRef $subject, AccessScope $scope, ?Model $model = null, bool $primaryRequested = false, bool $modelResolved = false): array
    {
        return $this->qualifier->roles($panel, $subject, $scope, $model, $primaryRequested, $modelResolved);
    }

    public function permissionSet(Panel $panel, SubjectRef $subject, AccessScope $scope, ?Model $model = null, bool $primaryRequested = false): PermissionSet
    {
        return $this->qualifier->permissionSet($panel, $subject, $scope, $model, $primaryRequested);
    }

    /**
     * @internal
     *
     * @return array{AccessScope, ?Model}|null
     */
    public function admission(Panel $panel, SubjectRef $subject, AccessScope|TenantRef|null $scope = null, ?Model $model = null): ?array
    {
        return $this->qualifier->admission($panel, $subject, $scope, $model);
    }

    /** @internal */
    public function admissionScope(Panel $panel, SubjectRef $subject, AccessScope|TenantRef|null $scope = null, ?Model $model = null): ?AccessScope
    {
        return $this->qualifier->admissionScope($panel, $subject, $scope, $model);
    }

    /** @internal */
    public function hasQualifyingRole(
        Panel $panel,
        SubjectRef $subject,
        AccessScope $scope,
        ?Model $model = null,
        bool $modelResolved = false,
        bool $primaryRequested = false,
    ): bool {
        return $this->qualifier->hasQualifyingRole($panel, $subject, $scope, $model, $modelResolved, $primaryRequested);
    }

    /**
     * @internal
     *
     * @return list<AssignmentScopeRef>|null
     */
    public function roleScopes(Panel $panel, SubjectRef $subject, TenantRef $tenant, string $type, ?Model $model = null, bool $modelResolved = false): ?array
    {
        return $this->qualifier->roleScopes($panel, $subject, $tenant, $type, $model, $modelResolved);
    }

    /** @return array{Panel, PermissionKey} */
    public function resolve(Model|SubjectRef $subject, UnitEnum|string $permission, ?string $panel = null): array
    {
        $resolved = $this->resolver->resolve($subject, $permission, $panel);

        return [$resolved['panel'], $resolved['key'] ?? throw InvalidConfigurationException::failing('permission', 'A permission key is required.')];
    }

    /**
     * @param  list<AccessRequest>  $requests
     *
     * @throws DecisionSetTooLargeException when the requests name more distinct subjects than decision_sets.max_subjects
     */
    public function decideMany(array $requests, ?ActorRef $actor = null): DecisionSet
    {
        $subjects = [];
        foreach ($requests as $request) {
            $subjects[$request->subject()->type()."\0".$request->subject()->id()] = true;
        }

        if (count($subjects) > $this->config->maxSetSubjects()) {
            throw new DecisionSetTooLargeException(count($subjects), $this->config->maxSetSubjects());
        }
        $selected = [];
        foreach ($requests as $request) {
            [$panel] = $this->resolve($request->subject(), $request->permission()->full());
            $this->recursion->assertNotActive($this->recursion->operationKey($panel, $request), self::RECURSIVE_DECISION);
            $selected[] = [$panel, $request];
        }

        $now = self::utcNow();
        $set = $this->batch->evaluate(
            $selected,
            $actor,
            $now,
            enter: function (Panel $panel, AccessRequest $request): void {
                $this->recursion->enter($this->recursion->operationKey($panel, $request), self::RECURSIVE_DECISION);
            },
            leave: function (Panel $panel, AccessRequest $request): void {
                $this->recursion->leave($this->recursion->operationKey($panel, $request));
            },
        );
        foreach ($selected as $i => [$panel, $request]) {
            $this->traces->publish($panel, $request, $set->get($i), $actor, $now);
        }

        return $set;
    }

    public function decide(Panel $panel, AccessRequest $request, ?ActorRef $actor = null): Decision
    {
        return $this->evaluate($panel, $request, $actor)[0];
    }

    /** @template TModel of Model
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function visibleTo(Panel $panel, Builder $query, Model|SubjectRef|null $subject, UnitEnum|string $permission, ?AccessScope $scope = null): Builder
    {
        return $panel->sourceContainer()->make(Visibility::class)->visibleTo($panel, $query, $subject, $permission, $scope);
    }

    /** @internal Fixed clock for one bounded evaluation. */
    public function decideAt(Panel $panel, AccessRequest $request, DateTimeImmutable $now): Decision
    {
        return $this->evaluate($panel, $request, now: $now)[0];
    }

    public function explain(Panel $panel, AccessRequest $request, ?ActorRef $actor = null): Explanation
    {
        [$decision, $trace, $now] = $this->evaluate($panel, $request, $actor, diagnostic: true);

        return new Explanation($decision, $trace->steps(), $now, $request->subject(), $trace->resource());
    }

    /** @return array{Decision, Trace, DateTimeImmutable} */
    private function evaluate(Panel $panel, AccessRequest $request, ?ActorRef $actor = null, bool $diagnostic = false, ?DateTimeImmutable $now = null): array
    {
        if ($panel->id() !== $request->permission()->panel()) {
            throw new ConflictingPanelException('The selected panel differs from the request permission panel.');
        }

        return $this->recursion->guard(
            $this->recursion->operationKey($panel, $request),
            self::RECURSIVE_DECISION,
            function () use ($panel, $request, $actor, $diagnostic, $now): array {
                $now ??= self::utcNow();
                // One preparation, one consistent read of the sources, one evaluation: nothing here runs twice.
                $trace = new Trace($diagnostic || $request->isTraced(), diagnostic: $diagnostic);
                [$catalog, $definition, $frame, $denial] = $this->prepare->prepare($panel, $request, $actor, $trace, $now);
                $decision = $this->pipeline->evaluate($request, $frame, $catalog, $definition, $trace, $denial);
                $trace->finish();
                $this->traces->publish($panel, $request, $decision, $actor, $now);

                return [$decision, $trace, $now];
            },
        );
    }

    private static function utcNow(): DateTimeImmutable
    {
        if (Carbon::hasTestNow()) {
            return Carbon::now('UTC')->toDateTimeImmutable();
        }

        /** @var DateTimeZone|null $utc */
        static $utc = null;

        return new DateTimeImmutable('now', $utc ??= new DateTimeZone('UTC'));
    }
}
