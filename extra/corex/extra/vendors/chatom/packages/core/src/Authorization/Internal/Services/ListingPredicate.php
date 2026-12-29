<?php

declare(strict_types=1);

namespace Chatom\Authorization\Internal\Services;

use Illuminate\Database\Query\Builder;
use LogicException;
use Packman\Attributes\Internal;

/** Installed PHP adapters are trusted; validation confines their changes to the predicate. */
#[Internal]
final class ListingPredicate
{
    /** @param  callable(Builder): void  $constrain */
    public static function apply(Builder $core, callable $constrain): void
    {
        $predicate = $core->forNestedWhere();
        $before = (array) $predicate;
        $beforeBindings = $predicate->getRawBindings();
        $constrain($predicate);
        $after = (array) $predicate;
        unset($before['wheres'], $after['wheres']);
        $before['bindings'] = $beforeBindings;
        $before['bindings']['where'] = [];
        $after['bindings'] = $predicate->getRawBindings();
        $after['bindings']['where'] = [];

        if ($before !== $after || $predicate->getConnection() !== $core->getConnection()
            || $predicate->getGrammar() !== $core->getGrammar() || $predicate->getProcessor() !== $core->getProcessor()) {
            throw new LogicException('LISTING_POLICY_QUERY_MUTATION: an adapter may add only its nested predicate.');
        }
        $core->addNestedWhereQuery($predicate);
    }
}
