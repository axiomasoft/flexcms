<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Http\Controllers;

use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Http\Internal\Contract\HistoryCursor;
use Chatom\Http\Internal\Contract\HttpError;
use Chatom\Http\Internal\Contract\PaginationQuery;
use Chatom\Http\Internal\Controllers\Controller;
use Chatom\Messages\Internal\Data\RecoveryRequest;
use Chatom\Messages\Internal\Services\RecoveryService;
use Chatom\Operations\Pipeline\OperationSnapshot;
use Chatom\Spaces\Internal\SpaceRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Packman\Attributes\Internal;

/** Exposes the transport-neutral, membership-checked replacement snapshot. */
#[Internal]
final class RecoveryController extends Controller
{
    public function __construct(
        private readonly RecoveryService $recovery,
        private readonly SpaceRegistry $spaces,
    ) {}

    public function show(Request $request, string $channel): JsonResponse
    {
        $spaceId = $this->space($request) ?? 'default';
        $space = $this->spaces->get($spaceId);
        $checkpoint = $request->input('checkpoint');

        if ($checkpoint !== null && ! is_string($checkpoint)) {
            HttpError::validation(['checkpoint' => ['The checkpoint must be a string.']]);
        }

        $snapshot = $this->recovery->snapshot(
            new OperationSnapshot(
                operationId: 'recovery.snapshot',
                spaceId: $spaceId,
                connection: $space->connectionName(),
                actor: $this->actor($request),
                channelId: $channel,
            ),
            new RecoveryRequest(
                channelId: $channel,
                messageLimit: $this->paginationLimit($request) ?? PaginationQuery::defaultLimit($request, $space),
                presentedCheckpoint: $checkpoint,
            ),
            // Recovery answers a missing channel with a 200 `clear`, reason not_found; one the caller may not view
            // answers the same, also for a member a space policy hides it from. A viewable channel without a seat
            // keeps not_member.
            viewable: $this->viewable($request, $channel),
        );

        $messages = $snapshot['messages'];
        $oldest = is_array($messages) ? end($messages) : false;
        $snapshot['history_cursor'] = $snapshot['history_continuation'] !== null && is_array($oldest)
            ? HistoryCursor::wrap(
                $this->listScope($request, 'messages', $channel),
                new Cursor(['position' => $oldest['position'], 'id' => $oldest['id']], true)->encode(),
            )
            : null;

        return response()->json($snapshot);
    }

    private function viewable(Request $request, string $id): bool
    {
        $channel = resolve(ChannelRepository::class)->find(id: $id, space: $this->space($request));

        return $channel instanceof Channel && $this->mayView($request, $channel);
    }
}
