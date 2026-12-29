<?php

declare(strict_types=1);

namespace Chatom\Support\Internal;

use Chatom\Http\Internal\Contract\HistoryCursor;
use Chatom\Support\Contracts\ScopedCursorCodec;
use Packman\Attributes\Internal;

#[Internal]
final class HmacScopedCursorCodec implements ScopedCursorCodec
{
    public function encode(string $scope, string $seek): string
    {
        return HistoryCursor::wrap($scope, $seek);
    }

    public function decode(?string $input, string $scope): ?string
    {
        return HistoryCursor::unwrap($input, $scope);
    }
}
