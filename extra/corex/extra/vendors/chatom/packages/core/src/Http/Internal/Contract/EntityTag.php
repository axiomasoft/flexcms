<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Contract;

use Chatom\Errors\Enums\ErrorCode;
use Packman\Attributes\Internal;

/**
 * Strong ETag spelling of the domain expected revision (RFC 9110).
 * One clock: `If-Match: "3"` is revision 3. `*` is rejected — it would skip
 * the observed-revision rule.
 */
#[Internal]
final class EntityTag
{
    public static function format(int $revision): string
    {
        return '"'.$revision.'"';
    }

    public static function revisionFromIfMatch(?string $header): ?int
    {
        if ($header === null || trim($header) === '') {
            return null;
        }

        $trimmed = trim($header);

        if (str_contains($trimmed, ',')) {
            HttpError::validation(['If-Match' => ['If-Match must be a single strong quoted integer ETag.']]);
        }

        if ($trimmed === '*') {
            HttpError::abort(ErrorCode::InvalidIntent, 'If-Match * is not an observed revision.');
        }

        if (preg_match('/^W\/"(\d+)"$/D', $trimmed) === 1) {
            HttpError::abort(ErrorCode::InvalidIntent, 'Weak ETags are not accepted for revision preconditions.');
        }

        if (preg_match('/^"(\d+)"$/D', $trimmed, $matches) !== 1) {
            HttpError::validation(['If-Match' => ['If-Match must be a strong quoted integer ETag.']]);
        }

        $parsed = filter_var($matches[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($parsed === false) {
            HttpError::validation(['If-Match' => ['If-Match must be a strong quoted positive integer ETag.']]);
        }

        return $parsed;
    }
}
