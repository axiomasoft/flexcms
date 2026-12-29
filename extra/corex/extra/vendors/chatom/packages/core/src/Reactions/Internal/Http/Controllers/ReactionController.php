<?php

declare(strict_types=1);

namespace Chatom\Reactions\Internal\Http\Controllers;

use Chatom\Http\Internal\Controllers\Controller;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Models\Message;
use Chatom\Reactions\Internal\Http\Requests\AddReactionRequest;
use Chatom\Reactions\Internal\Http\Resources\ReactionResource;
use Chatom\Reactions\Internal\Services\ReactionService;
use Chatom\Reactions\Internal\Views\ReactionEntryViewMapper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Packman\Attributes\Internal;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Thin HTTP entry for reactions: add/remove through ReactionService (which owns
 * the membership + flag + grant rule via SenderAuthorization), message lookups
 * through the read repository, responses through ReactionResource. No Eloquent
 * calls and no re-implemented authorization here.
 */
#[Internal]
final class ReactionController extends Controller
{
    public function __construct(
        private readonly ReactionService $reactions,
        private readonly MessageRepository $messages,
        private readonly ReactionEntryViewMapper $views,
    ) {}

    /**
     * Add an reaction to a message (write). The reaction rule is enforced by
     * the service (ReactionNotAllowedException -> 403/422 mapping).
     */
    public function store(AddReactionRequest $request, string $message): JsonResponse
    {
        $model = $this->resolveMessage($request, $message);

        $reaction = $this->reactions->add(
            message: $model,
            actor: $this->actor($request),
            emoji: $request->emoji(),
        );

        return ReactionResource::make($this->views->map($reaction))
            ->response()
            ->setStatusCode(HttpResponse::HTTP_CREATED);
    }

    /**
     * Remove an reaction from a message (write, idempotent).
     */
    public function destroy(AddReactionRequest $request, string $message): Response
    {
        $model = $this->resolveMessage($request, $message);

        $this->reactions->remove(
            message: $model,
            actor: $this->actor($request),
            emoji: $request->emoji(),
        );

        return response()->noContent();
    }

    private function resolveMessage(Request $request, string $id): Message
    {
        return $this->visibleMessageOrFail($request, $this->messages->find(id: $id, space: $this->space($request)), $id);
    }
}
