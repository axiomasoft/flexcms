<?php

declare(strict_types=1);

namespace Flex\Publication\Http;

use Closure;
use DateTimeImmutable;
use Flex\Access\Contracts\AccessChecker;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Enums\PrincipalType;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Data\ApprovalConsumption;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Internal\CanonicalJson;
use Flex\Tools\Mcp\Laravel\ElicitationUrlIssuer;
use Flex\Workflow\Approvals\ApprovalBatch;
use Flex\Workflow\Approvals\ApprovalBatchException;
use Flex\Workflow\Approvals\ApprovalBatchRepository;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * URL-mode Elicitation approval endpoints (`/admin/approvals/{batchId}`):
 * allows authenticated human staff to review and approve/reject pending AI agent batches.
 * Chat-text confirmation is strictly rejected (`ElicitationUrlIssuer::assertAdminUiConfirmationOnly`).
 */
final readonly class ApprovalBatchController
{
    public const array SECURITY_HEADERS = [
        'Cache-Control' => 'private, no-store',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    /**
     * @param  (Closure(ExecutionContext, Principal, string, ?string, ?string, ?string): array<string, mixed>)|null  $executeRelease
     */
    public function __construct(
        private ApprovalBatchRepository $approvals,
        private AccessChecker $access,
        private AuthFactory $auth,
        private ?Closure $executeRelease = null,
    ) {}

    public function show(Request $request, string $batchId): JsonResponse
    {
        $staff = $this->authenticatedStaff();
        if (! $staff instanceof Principal) {
            return $this->problem(401, 'authentication_required', 'Staff authentication is required to review approvals.');
        }

        $token = $request->query('token');
        if (! is_string($token) || trim($token) === '') {
            return $this->problem(400, 'missing_elicitation_token', 'Elicitation token is required.');
        }

        $batch = $this->reviewableBatch($request, $staff, $batchId, trim($token));
        if ($batch instanceof JsonResponse) {
            return $batch;
        }

        return new JsonResponse([
            'batchId' => $batch->id,
            'status' => $batch->status,
            'batchKey' => $batch->batchKey,
            'scopeType' => $batch->scopeType,
            'scopeId' => $batch->scopeId,
            'requestedBy' => $batch->requestedBy,
            'agentClientId' => $batch->agentClientId,
            'payloadHash' => $batch->payloadHash,
            'items' => $batch->items,
            'expiresAt' => $batch->expiresAt->format(DATE_ATOM),
            'createdAt' => $batch->createdAt->format(DATE_ATOM),
            'decidedAt' => $batch->decidedAt?->format(DATE_ATOM),
        ], 200, self::SECURITY_HEADERS);
    }

    public function decide(Request $request, string $batchId): JsonResponse
    {
        $staff = $this->authenticatedStaff();
        if (! $staff instanceof Principal) {
            return $this->problem(401, 'authentication_required', 'Staff authentication is required to decide approvals.');
        }

        $source = is_string($request->input('confirmationSource')) ? $request->input('confirmationSource') : 'admin_ui';
        try {
            ElicitationUrlIssuer::assertAdminUiConfirmationOnly($source);
        } catch (\InvalidArgumentException $e) {
            return $this->problem(403, 'invalid_confirmation_source', $e->getMessage());
        }

        $token = $request->input('token', $request->query('token'));
        $decision = is_string($request->input('decision')) ? strtolower(trim($request->input('decision'))) : '';
        if (! is_string($token) || trim($token) === '') {
            return $this->problem(400, 'missing_elicitation_token', 'Elicitation token is required.');
        }
        if (! in_array($decision, ['approve', 'reject'], true)) {
            return $this->problem(422, 'invalid_decision', "Decision must be 'approve' or 'reject'.");
        }

        $batch = $this->reviewableBatch($request, $staff, $batchId, trim($token));
        if ($batch instanceof JsonResponse) {
            return $batch;
        }
        if ($batch->status !== 'pending') {
            return $this->problem(409, 'approval_batch_already_decided', "Approval batch is already '{$batch->status}'.");
        }

        if ($batch->expiresAt <= new DateTimeImmutable) {
            return $this->problem(410, 'approval_batch_expired', 'Approval batch has expired.');
        }

        try {
            if ($decision === 'approve') {
                $this->approvals->approve($batch->id, $staff->principalId());
            } else {
                $this->approvals->reject($batch->id, $staff->principalId());
            }
        } catch (ApprovalBatchException $e) {
            return $this->problem($e->httpStatus, $e->errorCode, $e->getMessage());
        }

        return new JsonResponse([
            'batchId' => $batch->id,
            'status' => $decision === 'approve' ? 'approved' : 'rejected',
            'decidedBy' => $staff->principalId(),
        ], 200, self::SECURITY_HEADERS);
    }

    public function execute(Request $request, string $batchId): JsonResponse
    {
        $staff = $this->authenticatedStaff();
        if (! $staff instanceof Principal) {
            return $this->problem(401, 'authentication_required', 'Staff authentication is required to execute approvals.');
        }

        $token = $request->input('token', $request->query('token'));
        if (! is_string($token) || trim($token) === '') {
            return $this->problem(400, 'missing_elicitation_token', 'Elicitation token is required.');
        }

        $batch = $this->reviewableBatch($request, $staff, $batchId, trim($token));
        if ($batch instanceof JsonResponse) {
            return $batch;
        }

        $context = $request->attributes->get(ExecutionContext::class);
        if (! $context instanceof ExecutionContext) {
            return $this->problem(404, 'approval_batch_not_found', 'Approval batch not found.');
        }

        if (! $this->executeRelease instanceof Closure) {
            return $this->problem(503, 'release_execution_unavailable', 'Approval execution handler is not configured.');
        }

        $theme = is_string($request->input('theme')) && $request->input('theme') !== '' ? $request->input('theme') : null;
        $releaseId = is_string($request->input('releaseId')) && $request->input('releaseId') !== '' ? $request->input('releaseId') : null;
        $payloadHash = is_string($request->input('payloadHash')) && trim($request->input('payloadHash')) !== ''
            ? trim($request->input('payloadHash'))
            : null;

        try {
            $result = ($this->executeRelease)($context, $staff, $batch->id, $theme, $releaseId, $payloadHash);
        } catch (PublicationException|ApprovalBatchException $e) {
            return $this->problem(
                $e->httpStatus,
                $e->errorCode,
                $e->getMessage(),
                $e instanceof PublicationException ? $e->details : [],
            );
        }

        return new JsonResponse($result, 200, self::SECURITY_HEADERS);
    }

    private function authenticatedStaff(): ?Principal
    {
        $user = $this->auth->guard()->user();

        return $user instanceof Principal && $user->principalType() === PrincipalType::User ? $user : null;
    }

    /**
     * Finds the batch by its token, only when it belongs to the site of this request and the staff
     * member may publish there. Returns the problem to answer with otherwise.
     */
    private function reviewableBatch(Request $request, Principal $staff, string $batchId, string $token): ApprovalBatch|JsonResponse
    {
        $context = $request->attributes->get(ExecutionContext::class);
        $batch = $this->approvals->findByToken($token);
        if (! $context instanceof ExecutionContext
            || ! $batch instanceof ApprovalBatch
            || $batch->id !== $batchId
            || $batch->installationId !== $context->installationId
            || $batch->scopeType !== $context->scope->scopeType
            || $batch->scopeId !== $context->scope->scopeId
            || CanonicalJson::encode($batch->items[0]['context'] ?? []) !== CanonicalJson::encode(ApprovalConsumption::context($context))) {
            return $this->problem(404, 'approval_batch_not_found', 'Approval batch not found.');
        }
        if (! $this->access->allowed($staff, 'cms.publication', 'publish')) {
            return $this->problem(403, 'forbidden', 'Publishing permission is required for this approval batch.');
        }

        return $batch;
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function problem(int $status, string $code, string $detail, array $details = []): JsonResponse
    {
        $body = [
            'type' => 'urn:flexcms:problem:'.str_replace('_', '-', $code),
            'title' => $code,
            'status' => $status,
            'code' => $code,
            'detail' => $detail,
        ];
        if ($details !== []) {
            $body['details'] = $details;
        }

        return new JsonResponse($body, $status, self::SECURITY_HEADERS + ['Content-Type' => 'application/problem+json']);
    }
}
