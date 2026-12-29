<?php

declare(strict_types=1);

namespace Chatom\Search\Internal\Drivers;

use Chatom\Messages\Contracts\SearchDriver;
use Chatom\Messages\Data\SearchQuery;
use Chatom\Messages\Data\SearchResult;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Support\Internal\KeyShape;
use Illuminate\Database\Eloquent\Builder;
use Packman\Attributes\Internal;

/**
 * Zero-infrastructure search backed by the messages table itself: the database is the index, so {@see search()} runs
 * a scoped substring match over the message bodies of one channel in the space of the query and answers with ids,
 * newest first, in pages of a keyset cursor. This is the default driver — it works everywhere with no external
 * service, trading ranking/typo-tolerance for zero setup.
 *
 * It does not decide visibility: a deleted message is not a candidate, but a pending or hidden one is, because a
 * moderator of the channel is shown it. Core reads the ids back in the same space and narrows them with
 * MessageVisibility for the viewer, so no id reaches a response without that decision.
 *
 * Portability over power: the query is a `LIKE %term%` with an explicit `ESCAPE '!'` clause (without it SQLite and
 * PostgreSQL ignore the escaping done by {@see escapeLike()}, dropping legitimate `_`/`%` matches) and a `LOWER(...)`
 * wrapper for case-insensitivity that holds on every supported database.
 */
#[Internal]
final readonly class DatabaseSearchDriver implements SearchDriver
{
    private const int MAX_QUERY_LENGTH = 512;

    public function __construct(private SpaceDefinitions $spaces) {}

    public function search(SearchQuery $query): SearchResult
    {
        $trimmed = trim($query->text);

        if ($trimmed === '' || $query->limit < 1) {
            return new SearchResult(messageIds: []);
        }

        if (mb_strlen($trimmed) > self::MAX_QUERY_LENGTH) {
            $trimmed = mb_substr($trimmed, 0, self::MAX_QUERY_LENGTH);
        }

        $model = $this->message($query);
        $pattern = '%'.$this->escapeLike(value: $trimmed).'%';
        $key = $model->getKeyName();

        $strategy = $this->spaces->get($query->space)->idStrategyKey();
        $builder = $model->newQuery()->where('channel_id', KeyShape::bind($strategy, $query->channelId));
        $builder->getQuery()
            ->whereNotNull('body')
            // An explicit ESCAPE clause is mandatory: without it SQLite and PostgreSQL have no default LIKE escape
            // character, so the `!` produced by escapeLike() would be matched literally and a body containing
            // `_`/`%` (e.g. `file_name`, `50%`) would never match. `LOWER(...)` makes the match portably
            // case-insensitive (notably on PostgreSQL, where LIKE is case-sensitive); typo-tolerance and ranking
            // still belong to a dedicated engine driver. The escape is `!`, not a backslash: `ESCAPE '\'` is a
            // syntax error on MySQL.
            ->whereRaw("LOWER(body) LIKE LOWER(?) ESCAPE '!'", [$pattern]);
        $this->after($builder, $key, $query->cursor, $strategy);

        // One row more than asked tells whether another page exists without a count.
        $rows = $builder->latest()
            ->orderByDesc($key)
            ->limit($query->limit + 1)
            ->get([$key, 'created_at']);

        $page = $rows->take($query->limit);
        $ids = [];
        foreach ($page as $row) {
            $ids[] = $this->keyOf($row);
        }
        $last = $page->last();

        return new SearchResult(
            messageIds: $ids,
            nextCursor: $rows->count() > $query->limit && $last instanceof Message ? $this->cursorOf($last) : null,
        );
    }

    /**
     * Keep the rows after the position the cursor names. A cursor this driver did not issue starts from the top.
     *
     * @param  Builder<Message>  $builder
     */
    private function after(Builder $builder, string $key, ?string $cursor, string $strategy): void
    {
        $position = $cursor === null ? null : json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true);

        if (! is_array($position) || count($position) !== 2 || ! is_string($position[0] ?? null) || ! is_string($position[1] ?? null)) {
            return;
        }
        [$createdAt, $id] = $position;

        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d+)?\z/', $createdAt) !== 1
            || ! $builder->getModel()->acceptsChatomKey($id)) {
            return;
        }
        $boundId = KeyShape::bind($strategy, $id);

        $builder->where(static function (Builder $where) use ($key, $createdAt, $boundId): void {
            $where->where('created_at', '<', $createdAt)
                ->orWhere(static function (Builder $tie) use ($key, $createdAt, $boundId): void {
                    $tie->where('created_at', '=', $createdAt)->where($key, '<', $boundId);
                });
        });
    }

    private function cursorOf(Message $row): string
    {
        $createdAt = $row->getRawOriginal('created_at');
        $position = json_encode([is_string($createdAt) ? $createdAt : '', $this->keyOf($row)], JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($position), '+/', '-_'), '=');
    }

    private function keyOf(Message $row): string
    {
        /** @var int|string $key Persisted message primary key. */
        $key = $row->getKey();

        return (string) $key;
    }

    /** A fresh model instance of the message class of the query's space, so the query lands in that space's table. */
    private function message(SearchQuery $query): Message
    {
        /** @var class-string<Message> $class */
        $class = $this->spaces->get($query->space)->model('message');

        $model = new $class;
        $model->setTable($this->spaces->get($query->space)->table('messages'));
        resolve(SpaceTransactions::class)->assertSame($query->space, $model);

        return $model;
    }

    /** Escape LIKE wildcards in the user term so a literal `%`/`_` matches itself instead of acting as a wildcard. */
    private function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
