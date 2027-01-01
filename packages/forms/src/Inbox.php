<?php

declare(strict_types=1);

namespace Flex\Forms;

use Flex\Access\Contracts\AccessChecker;
use Flex\Forms\Exceptions\FormException;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Support\Str;

/**
 * Authorized submission inbox backed by `core/access` (`AccessChecker`, default-deny)
 * and `FormsRepository`.
 */
final readonly class Inbox
{
    public function __construct(
        private FormsRepository $repository,
        private AccessChecker $accessChecker,
    ) {}

    /** @return list<\stdClass> */
    public function index(ExecutionContext $scope, Principal $actor): array
    {
        $this->authorize($actor, 'submissions.read');

        return $this->repository->listSubmissions($scope);
    }

    public function delete(string $submissionId, ExecutionContext $scope, Principal $actor): void
    {
        $this->authorize($actor, 'submissions.delete');
        if (! Str::isUuid($submissionId)) {
            throw new FormException('hidden', 404);
        }

        if (! $this->repository->deleteSubmission($scope, $submissionId)) {
            throw new FormException('hidden', 404);
        }
    }

    private function authorize(Principal $actor, string $permission): void
    {
        if (! $this->accessChecker->allowed($actor, FormsModule::ENTITY_SUBMISSION, $permission)) {
            throw new FormException('forbidden', 403);
        }
    }
}
