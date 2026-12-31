<?php

declare(strict_types=1);

namespace Flex\Operations\Invocation\Internal;

use Flex\Operations\Errors\Enums\OperationsErrorCode;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Validation\Laravel\JsonCanonical;
use Flex\Operations\Validation\Laravel\SchemaProfile;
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
            if (strlen($body) > SchemaProfile::MAX_PAYLOAD_BYTES) {
                throw new ApiError(errorCode: OperationsErrorCode::InputEnvelopeInvalid, status: 422, message: 'JSON request body exceeds maximum size.');
            }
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
