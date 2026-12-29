<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Services;

use Chatom\Actors\Data\ActorRef;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Forum\Taxonomy\Internal\Persistence\ForumCategoryReadRepository;
use Chatom\Forum\Taxonomy\Internal\Persistence\ForumTagReadRepository;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Contracts\ScopedCursorCodec;
use Illuminate\Pagination\Cursor;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Packman\Attributes\Internal;

/** Shared HTTP/port normalization, scope validation and integrity codec; no Request dependency. */
#[Internal]
final readonly class ForumReadContext
{
    public function __construct(
        private ForumSettings $settings,
        private PaginationLimits $limits,
        private SpaceDefinitions $spaces,
        private ForumCategoryReadRepository $categories,
        private ForumTagReadRepository $tags,
        private ScopedCursorCodec $cursors,
    ) {}

    public function validate(SpaceId $space, int $limit = 1): void
    {
        if ($space->value !== $this->settings->space) {
            throw new InvalidArgumentException('Forum reads require the configured Forum space.');
        }
        ForumReadInput::limit($limit, $this->limits->maxLimit);
    }

    public function category(?string $slug, string $noMatch): ?string
    {
        return $slug === null ? null : (($category = $this->categories->findBySlug($slug)) instanceof ForumCategory ? (string) $category->id : $noMatch);
    }

    public function tag(?string $slug, string $noMatch): ?string
    {
        return $slug === null ? null : (($tag = $this->tags->findBySlug($slug)) instanceof ForumTag ? (string) $tag->id : $noMatch);
    }

    /** @param array<string, scalar|null> $criteria */
    public function scope(SpaceId $space, ActorRef $viewer, string $endpoint, array $criteria): string
    {
        return $endpoint.':'.$space->value.':'.json_encode([
            'viewer' => (string) $viewer, 'storage' => hash('sha256', $this->spaces->get($space)->storageFingerprint()),
            'criteria' => $criteria,
        ], JSON_THROW_ON_ERROR);
    }

    public function cursor(?string $input, string $scope): ?string
    {
        $raw = $this->cursors->decode($input, $scope);

        if ($raw !== null && Cursor::fromEncoded($raw) === null) {
            throw ValidationException::withMessages(['cursor' => ['invalid_cursor']]);
        }

        return $raw;
    }

    public function next(?string $raw, string $scope): ?string
    {
        return $raw === null ? null : $this->cursors->encode($scope, $raw);
    }
}
