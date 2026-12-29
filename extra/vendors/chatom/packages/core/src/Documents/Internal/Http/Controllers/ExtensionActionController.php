<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Http\Controllers;

use Chatom\Documents\Internal\Http\Requests\ExtensionActionRequest;
use Chatom\Documents\Internal\Services\ExtensionActionService;
use Chatom\Http\Internal\Controllers\Controller;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Models\Message;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Packman\Attributes\Internal;

/**
 * Thin HTTP entry for the interactive-action round-trip,
 * symmetric with ReactionController: resolve the message space-aware through the
 * read repository, delegate the whole transition to ExtensionActionService (which
 * routes to the kind's handler — the handler owns authorization AND the idempotent
 * state change), and return the actor's projected state. No Eloquent calls and no
 * re-implemented authorization here.
 *
 * The response body IS the source of truth for the actor's own view (e.g. their
 * `voted` bit); the shared broadcast (extension.updated, actor-tagged) syncs every
 * other client and fires only on a real transition.
 */
#[Internal]
final class ExtensionActionController extends Controller
{
    public function __construct(
        private readonly MessageRepository $messages,
        private readonly ExtensionActionService $actions,
    ) {}

    /**
     * Act on an extension instance within a message (write). Domain exceptions map
     * to HTTP: unknown message -> 404 (resolved here), and from ExtensionActionService
     * a membership/grant denial -> a UNIFORM 403 raised BEFORE the instance is
     * resolved (no info leak), an unknown node/child row -> 404 and a non-interactive
     * kind -> 422 (both members-only, after the 403 gate).
     */
    public function store(ExtensionActionRequest $request, string $message, string $instance): JsonResponse
    {
        return $this->respond(request: $request, message: $message, instance: $instance, receiptOnly: false);
    }

    /** Re-project an existing committed action without running it again. */
    public function replay(ExtensionActionRequest $request, string $message, string $instance): JsonResponse
    {
        return $this->respond(request: $request, message: $message, instance: $instance, receiptOnly: true);
    }

    private function respond(ExtensionActionRequest $request, string $message, string $instance, bool $receiptOnly): JsonResponse
    {
        $model = $this->resolveMessage($request, $message);

        $result = $this->actions->actWithReceipt(
            message: $model,
            instanceId: $instance,
            actionId: $request->actionId(),
            value: $request->value(),
            actor: $this->actor($request),
            idempotencyKey: $request->idempotencyKey(),
            space: $this->space($request),
            receiptOnly: $receiptOnly,
        );

        return new JsonResponse(data: ['data' => $result->viewerState, 'event_id' => $result->eventId]);
    }

    private function resolveMessage(Request $request, string $id): Message
    {
        return $this->visibleMessageOrFail($request, $this->messages->find(id: $id, space: $this->space($request)), $id);
    }
}
