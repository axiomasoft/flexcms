<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Http\Controllers;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Attachments\Exceptions\AttachmentsDisabledException;
use Chatom\Attachments\Internal\Http\Requests\UploadAttachmentRequest;
use Chatom\Attachments\Internal\Http\Resources\AttachmentResource;
use Chatom\Attachments\Internal\Services\AttachmentService;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Channels\Contracts\ChannelSnapshotReader;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Exceptions\ChannelArchivedException;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Http\Concerns\ResolvesChatomHttp;
use Chatom\Spaces\Contracts\Spaces;
use Chatom\Spaces\Data\FindSpace;
use Chatom\Spaces\Data\SpaceId;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller as HttpController;
use Packman\Attributes\Internal;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Thin HTTP entry for attachment uploads: resolve the channel through the
 * service (space-aware), require the actor to be a member (send-authorized),
 * require the space's 'attachments' feature to be on, then hand the file to
 * AttachmentService (which validates type/size and stores the binary behind the
 * StorageDriver) and return its metadata. No Eloquent calls and no storage logic
 * live here.
 */
#[Internal]
final class AttachmentController extends HttpController
{
    use ResolvesChatomHttp;

    public function __construct(
        private readonly ChannelSnapshotReader $channels,
        private readonly ChannelAccess $access,
        private readonly Spaces $spaces,
        private readonly Authorizer $authorization,
        private readonly ActorDirectory $actors,
        private readonly AttachmentService $attachments,
    ) {}

    /**
     * Store an uploaded file against a channel (write). Membership is the access
     * gate (send-authorized); the space feature flag gates the capability.
     */
    public function store(UploadAttachmentRequest $request, string $channel): JsonResponse
    {
        $actor = $this->actor($request);
        $actorRef = $this->actors->refOf($actor);
        $space = $this->space($request);
        $spaceId = SpaceId::from($space ?? 'default');
        $model = $this->resolveChannel($spaceId, $actorRef, $channel);

        $this->authorization->authorize($actorRef, ChannelAction::SendMessage, $model, $spaceId);

        $this->assertAttachmentsEnabled($spaceId);

        $attachment = $this->attachments->uploadToChannel(
            channel: $model,
            file: $request->file('file'),
            space: $space,
            actor: $actor,
        );

        return AttachmentResource::make($attachment)
            ->response()
            ->setStatusCode(HttpResponse::HTTP_CREATED);
    }

    /**
     * Refuse the upload (422) when the channel's space has attachments turned off.
     */
    private function assertAttachmentsEnabled(SpaceId $spaceId): void
    {
        $space = $this->spaces->find(new FindSpace($spaceId));

        if (! in_array('attachments', $space->features, true)) {
            throw AttachmentsDisabledException::forSpace($space->id->value);
        }
    }

    /**
     * Resolve a route-bound channel through the service (space-aware read), 404 on
     * absence. The controller never queries Eloquent directly.
     */
    private function resolveChannel(SpaceId $space, ActorRef $actor, string $id): ChannelId
    {
        $channel = ChannelId::from($id);

        $snapshot = $this->channels->find($space, $channel);

        if (! $snapshot instanceof ChannelSnapshot || ! $this->access->view($space, $channel, $actor)) {
            throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$id}].");
        }

        if ($snapshot->archivedAt instanceof DateTimeImmutable) {
            throw ChannelArchivedException::forMessage("Chatom channel [{$id}] is archived.", ['channel_id' => $id]);
        }

        return $channel;
    }
}
