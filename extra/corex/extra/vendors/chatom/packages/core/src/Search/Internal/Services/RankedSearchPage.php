<?php

declare(strict_types=1);

namespace Chatom\Search\Internal\Services;

use Chatom\Messages\Contracts\SearchDriver;
use Chatom\Messages\Data\SearchQuery;
use Chatom\Messages\Data\SearchResult;
use Closure;
use Packman\Attributes\Internal;

#[Internal]
final class RankedSearchPage
{
    /** @param Closure(list<string>): list<string> $shown */
    public static function read(SearchDriver $driver, SearchQuery $query, int $ceiling, Closure $shown): SearchResult
    {
        if ($query->limit < 1 || $ceiling < 1) {
            return new SearchResult([]);
        }

        $found = [];
        $examined = 0;
        $seen = [];
        $visited = [];
        $next = $query->cursor;

        do {
            $ask = min($query->limit - count($found), $ceiling - $examined);
            $answer = $driver->search(new SearchQuery(
                space: $query->space,
                channelId: $query->channelId,
                text: $query->text,
                limit: $ask,
                cursor: $next,
            ));
            if ($next !== null) {
                $visited[$next] = true;
            }
            $next = $answer->nextCursor;
            if ($next !== null && isset($visited[$next])) {
                $next = null;
            }

            // Charge every ranked entry, including repeats, against the refill budget.
            $entries = array_slice($answer->messageIds, 0, $ask);
            $examined += count($entries);
            $ids = [];
            foreach ($entries as $id) {
                if (! isset($seen[$id])) {
                    $seen[$id] = true;
                    $ids[] = $id;
                }
            }

            if ($ids !== []) {
                array_push($found, ...$shown($ids));
            }
        } while (count($found) < $query->limit && $next !== null && $entries !== [] && $examined < $ceiling);

        return new SearchResult(messageIds: $found, nextCursor: $next);
    }
}
