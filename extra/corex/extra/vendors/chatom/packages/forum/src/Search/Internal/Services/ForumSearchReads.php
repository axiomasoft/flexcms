<?php

declare(strict_types=1);

namespace Chatom\Forum\Search\Internal\Services;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Forum\Contracts\ForumSearch;
use Chatom\Forum\Data\ForumSearchHitView;
use Chatom\Forum\Data\ForumSearchQuery;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Search\Internal\Data\ForumSearchQuery as ResolvedQuery;
use Chatom\Forum\Search\Internal\Data\ForumSearchResults;
use Chatom\Forum\Search\Internal\Enums\ForumSearchSort;
use Chatom\Forum\Search\Internal\Models\ForumSearchDocument;
use Chatom\Forum\Topics\Internal\Services\ForumReadContext;
use Chatom\Messages\Data\MessageId;
use Chatom\Support\Data\Page;
use DateTimeImmutable;
use LogicException;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ForumSearchReads implements ForumSearch
{
    public function __construct(private ForumSearchService $search, private ForumReadContext $context) {}

    public function search(ForumSearchQuery $query): Page
    {
        ['results' => $results, 'scope' => $scope] = $this->results($query);
        $rows = $results->page?->items() ?? $results->topN?->all() ?? [];
        $items = array_map(static fn (ForumSearchDocument $row): ForumSearchHitView => new ForumSearchHitView(
            MessageId::from((string) $row->message_id), ChannelId::from((string) $row->channel_id),
            StoredValue::string($row->getAttribute('topic_slug')), self::excerpt($row->body_text),
            ActorRef::of($row->author_type, $row->author_id), DateTimeImmutable::createFromInterface($row->created_at ?? throw new LogicException('Search document has no created timestamp.')),
        ), $rows);

        return new Page(array_values($items), $this->context->next($results->page?->nextCursor()?->encode(), $scope));
    }

    /** @return array{results: ForumSearchResults, scope: string} */
    public function results(ForumSearchQuery $query): array
    {
        $this->context->validate($query->space, $query->limit);
        $resolved = new ResolvedQuery($query->term,
            $this->context->category($query->categorySlug, ResolvedQuery::noMatch()),
            $this->context->tag($query->tagSlug, ResolvedQuery::noMatch()), $query->author,
            $query->solved, ForumSearchSort::from($query->sort->value), $query->viewer);
        $scope = $this->context->scope($query->space, $query->viewer, 'forum-search', [
            'term' => $resolved->term, 'category' => $resolved->categoryId, 'tag' => $resolved->tagId,
            'author' => $resolved->authorId instanceof ActorRef ? (string) $resolved->authorId : null,
            'solved' => $resolved->solved, 'sort' => $resolved->sort->value,
        ]);
        $cursor = $this->context->cursor($query->cursor, $scope);

        return ['results' => $this->search->search($resolved, $cursor, $query->limit), 'scope' => $scope];
    }

    public static function excerpt(string $body): string
    {
        $body = trim((string) preg_replace('/\\s+/', ' ', $body));

        return mb_strlen($body) <= 200 ? $body : rtrim(mb_substr($body, 0, 200)).'…';
    }
}
