<?php

declare(strict_types=1);

namespace FlexCMS\Forms;

use FlexCMS\Access\Contracts\AccessChecker;
use FlexCMS\Forms\Exceptions\FormException;
use FlexCMS\Forms\Internal\FormScope;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Support\Str;

/**
 * Authorized submission inbox backed by `core/access` (`AccessChecker`, default-deny)
 * and `FormsRepository`.
 */
final readonly class Inbox
{
    public function __construct(
        private ?FormsRepository $repository = null,
        private ?AccessChecker $accessChecker = null,
    ) {}

    /** @return list<\stdClass> */
    public function index(?object $scope = null, ?object $actor = null): array
    {
        $resolvedScope = $this->resolveScope($scope);
        $this->authorize($actor, 'submissions.read');

        return $this->repo()->listSubmissions($resolvedScope);
    }

    public function delete(string $submissionId, ?object $scope = null, ?object $actor = null): void
    {
        $resolvedScope = $this->resolveScope($scope);
        $this->authorize($actor, 'submissions.delete');
        if (! Str::isUuid($submissionId)) {
            throw new FormException('hidden', 404);
        }

        if (! $this->repo()->deleteSubmission($resolvedScope, $submissionId)) {
            throw new FormException('hidden', 404);
        }
    }

    private function authorize(?object $actor, string $permission): void
    {
        $principal = $actor;
        if ($principal === null && function_exists('app') && app()->bound(Guard::class)) {
            $user = app(Guard::class)->user();
            $principal = is_object($user) ? $user : null;
        }
        if (! $principal instanceof Principal) {
            throw new FormException('forbidden', 403);
        }

        $checker = $this->accessChecker
            ?? (function_exists('app') && app()->bound(AccessChecker::class) ? app(AccessChecker::class) : null);
        if (! $checker instanceof AccessChecker) {
            throw new FormException('forbidden', 403);
        }

        if (! $checker->allowed($principal, FormsModule::ENTITY_SUBMISSION, $permission)) {
            throw new FormException('forbidden', 403);
        }
    }

    private function resolveScope(?object $scope): FormScope
    {
        if ($scope !== null) {
            return FormScope::from($scope);
        }
        if (function_exists('app') && app()->bound(ExecutionContext::class)) {
            return FormScope::from(app(ExecutionContext::class));
        }

        throw new FormException('forbidden', 403);
    }

    private function repo(): FormsRepository
    {
        return $this->repository ?? new FormsRepository;
    }
}
