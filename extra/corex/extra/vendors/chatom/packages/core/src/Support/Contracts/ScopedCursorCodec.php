<?php

declare(strict_types=1);

namespace Chatom\Support\Contracts;

use Illuminate\Http\Exceptions\HttpResponseException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Authenticated, readable pagination envelopes. Callers supply the complete audience/filter
 * scope and validate their own seek format; neither scope nor seek may contain secrets.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface ScopedCursorCodec
{
    public function encode(string $scope, string $seek): string;

    /**
     * Null or empty input starts a listing. Preserves the existing HTTP cursor validation response.
     *
     * @throws HttpResponseException When integrity, version, size or scope validation fails.
     */
    public function decode(?string $input, string $scope): ?string;
}
