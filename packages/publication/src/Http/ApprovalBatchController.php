<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Http;

use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Tools\Mcp\Laravel\ElicitationUrlIssuer;
use FlexCMS\Workflow\Approvals\ApprovalBatch;
use FlexCMS\Workflow\Approvals\ApprovalBatchRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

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

    public function __construct(
        private ApprovalBatchRepository $approvals,
    ) {}

    public function show(Request $request, string $batchId): JsonResponse
    {
        $staffId = $this->requireAuthenticatedStaff();
        if ($staffId === null) {
            return $this->problem(401, 'authentication_required', 'Staff authentication is required to review approvals.');
        }

        $token = $request->query('token');
        if (! is_string($token) || trim($token) === '') {
            return $this->problem(400, 'missing_elicitation_token', 'Elicitation token is required.');
        }

        $batch = $this->approvals->findByToken(trim($token));
        if (! $batch instanceof ApprovalBatch || $batch->id !== $batchId) {
            return $this->problem(404, 'approval_batch_not_found', 'Approval batch not found.');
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
        $staffId = $this->requireAuthenticatedStaff();
        if ($staffId === null) {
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

        $batch = $this->approvals->findByToken(trim($token));
        if (! $batch instanceof ApprovalBatch || $batch->id !== $batchId) {
            return $this->problem(404, 'approval_batch_not_found', 'Approval batch not found.');
        }
        if ($batch->status !== 'pending') {
            return $this->problem(409, 'approval_batch_already_decided', "Approval batch is already '{$batch->status}'.");
        }

        if ($decision === 'approve') {
            $this->approvals->approve($batch->id, $staffId);
        } else {
            $this->approvals->reject($batch->id, $staffId);
        }

        return new JsonResponse([
            'batchId' => $batch->id,
            'status' => $decision === 'approve' ? 'approved' : 'rejected',
            'decidedBy' => $staffId,
        ], 200, self::SECURITY_HEADERS);
    }

    private function requireAuthenticatedStaff(): ?string
    {
        $user = Auth::guard()->user();
        if (! is_object($user)) {
            return null;
        }
        if ($user instanceof Principal) {
            if ($user->principalType()->value === 'agent') {
                return null;
            }

            return $user->principalId();
        }
        $id = $user->getAuthIdentifier();

        return is_scalar($id) && (string) $id !== '' ? (string) $id : null;
    }

    private function problem(int $status, string $code, string $detail): JsonResponse
    {
        return new JsonResponse([
            'type' => 'urn:flexcms:problem:'.str_replace('_', '-', $code),
            'title' => $code,
            'status' => $status,
            'code' => $code,
            'detail' => $detail,
        ], $status, self::SECURITY_HEADERS + ['Content-Type' => 'application/problem+json']);
    }
}
