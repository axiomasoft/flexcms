<?php

declare(strict_types=1);

namespace Chatom\Http\Concerns;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Internal\Http\Middleware\ResolveChatomUser;
use Chatom\Authorization\Contracts\ChannelPolicies;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Http\Internal\Contract\PaginationQuery;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Internal\Reads\ReadVisibilityRule as MessageVisibility;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceSelector;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Exceptions\UnknownSpaceException;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Support\Internal\Values;
use Illuminate\Http\Request;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Request plumbing shared by HTTP controllers: the authenticated actor, the
 * space the bound SpaceSelector picks, cursor pagination and the visibility gate. Access decisions stay in the
 * policies; this trait only turns a boolean into the matching domain exception.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
trait ResolvesChatomHttp
{
    protected function actor(Request $request): Actor
    {
        /** @var Actor $actor */
        $actor = $request->attributes->get(ResolveChatomUser::ATTRIBUTE);

        return $actor;
    }

    /**
     * The space the bound SpaceSelector picks for the request, or null for the default space. An id the registry does
     * not know answers 404 (unknown_space) and never falls back to the default space.
     *
     * @throws UnknownSpaceException
     */
    protected function space(Request $request): ?string
    {
        $space = resolve(SpaceSelector::class)->select($request);

        if ($space === null || $space === '') {
            return null;
        }

        resolve(ScopeResolver::class)->requireSpace($space);

        return $space;
    }

    /**
     * @param  class-string<NotAMemberException|ActionNotAllowedException>  $exception
     *
     * @throws ChatomException
     */
    protected function authorizeOrFail(
        bool $allowed,
        string $message = 'This action is unauthorized.',
        string $exception = NotAMemberException::class,
    ): void {
        if (! $allowed) {
            throw $exception::forMessage($message);
        }
    }

    /**
     * Visibility before ability: a channel the actor may not view answers exactly like a missing one (the same 404
     * and body), so neither an id, a space selector nor a status code tells that a private channel exists. Ability
     * checks on a visible channel stay 403. Every channel-addressed endpoint resolves its channel through here.
     *
     * @throws ChannelNotFoundException
     */
    protected function visibleChannelOrFail(Request $request, ?Channel $channel, string $id): Channel
    {
        if (! $channel instanceof Channel || ! $this->mayView($request, $channel)) {
            throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$id}].");
        }

        return $channel;
    }

    /**
     * A message is visible when its channel is and MessageVisibility shows it: the stream, or on a $moderation route
     * (forum flag, hide, restore) the stream plus the withheld messages of a channel the actor moderates. Otherwise it
     * answers exactly like a missing message (404, same body, keyed by the requested id — never the id of its channel).
     *
     * @throws MessageNotFoundException
     */
    protected function visibleMessageOrFail(Request $request, ?Message $message, string $id, bool $moderation = false): Message
    {
        $channel = $message instanceof Message
            ? resolve(ChannelRepository::class)->find(id: Values::string($message->channel_id), space: $this->space($request))
            : null;

        if (! $message instanceof Message || ! $channel instanceof Channel || ! $this->mayView($request, $channel)
            || ! ($moderation ? MessageVisibility::forViewer($this->actor($request), $channel)
                : MessageVisibility::forActor(resolve(ActorDirectory::class)->refOf($this->actor($request)), SpaceId::from($channel->chatomSpaceId())))->shows($message)) {
            throw MessageNotFoundException::forMessage("Unknown chatom message [{$id}].");
        }

        return $message;
    }

    /**
     * The visibility gate for a resource addressed by its own key (a forum topic slug, a flag id) that lives in
     * $channel: $missing is the exception the endpoint throws when that key does not exist. A parent channel that is
     * gone (null) answers the same.
     *
     * @throws ChatomException
     */
    protected function visibleOrFail(Request $request, ?Channel $channel, ChatomException $missing): Channel
    {
        if (! $channel instanceof Channel || ! $this->mayView($request, $channel)) {
            throw $missing;
        }

        return $channel;
    }

    /** The one visibility decision of the HTTP layer: the channel policy of the channel's space. */
    protected function mayView(Request $request, Channel $channel): bool
    {
        return resolve(ChannelPolicies::class)->forChannel($channel)->view($this->actor($request), $channel);
    }

    protected function paginationLimit(Request $request): ?int
    {
        return PaginationQuery::limit($request);
    }

    protected function cursor(Request $request, string $scope): ?string
    {
        PaginationQuery::bindScope($request, $scope);

        return PaginationQuery::cursor($request, $scope);
    }

    protected function listScope(Request $request, string $feed, string $subject): string
    {
        return resolve(ScopeResolver::class)->tenantSegment().':'.$feed.':'.($this->space($request) ?? 'default').':'.$subject;
    }

    /** @param array<string, scalar|null> $criteria */
    protected function listingCursor(Request $request, string $feed, array $criteria = []): ?string
    {
        $space = resolve(SpaceDefinitions::class)->get(SpaceId::from($this->space($request) ?? 'default'));
        $viewer = resolve(ActorDirectory::class)->refOf($this->actor($request));
        $scope = $this->listScope($request, $feed, json_encode([
            'viewer' => (string) $viewer, 'storage' => hash('sha256', $space->storageFingerprint()), 'criteria' => $criteria,
        ], JSON_THROW_ON_ERROR));

        return $this->cursor($request, $scope);
    }
}
