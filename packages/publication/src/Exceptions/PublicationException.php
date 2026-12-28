<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Exceptions;

use RuntimeException;
use Throwable;

final class PublicationException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public readonly string $errorCode,
        public readonly int $httpStatus = 422,
        string $message = '',
        public readonly array $details = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message !== '' ? $message : $errorCode, $httpStatus, $previous);
    }

    /** @return array<string, mixed> */
    public function toProblem(string $requestId): array
    {
        $body = [
            'type' => 'urn:flex:problem:'.str_replace('_', '-', $this->errorCode),
            'status' => $this->httpStatus,
            'code' => $this->errorCode,
            'title' => $this->getMessage(),
            'requestId' => $requestId,
        ];
        if ($this->details !== []) {
            $body['details'] = $this->details;
        }

        return $body;
    }
}
