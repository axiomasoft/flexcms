<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Invocation\Internal;

use FlexCMS\Operations\Errors\Enums\OperationsErrorCode;
use FlexCMS\Operations\Errors\Exceptions\ApiError;
use FlexCMS\Operations\Validation\Laravel\JsonCanonical;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Override;
use Packman\Attributes\Internal;

/** @internal */
#[Internal]
final class JsonObjectEnvelopeReader implements InputEnvelopeReader
{
    #[Override]
    public function read(Request $request): array
    {
        if ($request->query->count() !== 0) {
            throw new ApiError(errorCode: OperationsErrorCode::InputEnvelopeInvalid, status: 422, message: 'Query parameters are not accepted with a request body.');
        }

        if (! $request->isJson()) {
            throw new ApiError(errorCode: OperationsErrorCode::UnsupportedMediaType, status: 415, message: 'A JSON request body is required.');
        }

        try {
            $body = $request->getContent();
            $input = JsonCanonical::decode(json: $body);
        } catch (InvalidArgumentException) {
            throw new ApiError(errorCode: OperationsErrorCode::InputEnvelopeInvalid, status: 422, message: 'Malformed JSON body.');
        }

        if (! is_array($input) || ! str_starts_with(ltrim($body), '{')) {
            throw new ApiError(errorCode: OperationsErrorCode::InputEnvelopeInvalid, status: 422, message: 'A JSON object body is required.');
        }

        return $input;
    }
}
