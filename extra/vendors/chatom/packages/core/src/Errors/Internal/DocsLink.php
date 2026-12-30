<?php

declare(strict_types=1);

namespace Chatom\Errors\Internal;

use Packman\Attributes\Internal;

/** Stable links from runtime messages to the documentation; every target is verified by CompileErrorMessageTest. */
#[Internal]
final class DocsLink
{
    public const string BASE = 'https://github.com/axiomasoft/chatom/blob/main/docs/';

    public static function to(string $page, string $anchor): string
    {
        return self::BASE.$page.'.md#'.$anchor;
    }
}
