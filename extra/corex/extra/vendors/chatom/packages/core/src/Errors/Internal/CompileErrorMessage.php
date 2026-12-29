<?php

declare(strict_types=1);

namespace Chatom\Errors\Internal;

use Packman\Attributes\Internal;

/** One format for every compile-time failure: counted header, one problem per line, a fix hint and a docs link. */
#[Internal]
final class CompileErrorMessage
{
    /** @param  non-empty-list<string>  $problems */
    public static function format(string $title, array $problems, string $hint, string $anchor): string
    {
        $count = count($problems);

        return $title.' ('.$count.' problem'.($count === 1 ? '' : 's')."):\n - ".implode("\n - ", $problems)
            ."\nFix: ".$hint
            ."\nDocs: ".DocsLink::to('operations/errors', $anchor);
    }
}
