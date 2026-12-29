<?php

declare(strict_types=1);

namespace Chatom\Reactions\Internal\Views;

use Chatom\Reactions\Data\ReactionView;
use Packman\Attributes\Internal;

#[Internal]
final class ReactionViewMapper
{
    /**
     * @param  array<string, int|array{count?: int, me?: bool}>  $summary
     * @return list<ReactionView>
     */
    public function summary(array $summary): array
    {
        $views = [];
        foreach ($summary as $emoji => $entry) {
            $views[] = new ReactionView(
                emoji: $emoji,
                count: is_array($entry) ? $entry['count'] ?? 0 : $entry,
                reactedByViewer: is_array($entry) && ($entry['me'] ?? false),
            );
        }

        return $views;
    }
}
