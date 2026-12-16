<?php

declare(strict_types=1);

namespace FlexCMS\Content\Exceptions;

use DomainException;
use Throwable;

final class ContentException extends DomainException
{
    /**
     * @param list<array{field?: string, code: string, message?: string}> $errors
     * @param array<string, mixed> $meta
     */
    public function __construct(
        public readonly string $errorCode,
        public readonly int $httpStatus,
        string $message = '',
        public readonly array $errors = [],
        public readonly array $meta = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message !== '' ? $message : $errorCode, $httpStatus, $previous);
    }

    public function problemType(): string
    {
        return 'urn:flex:problem:'.str_replace('_', '-', $this->errorCode);
    }

    /**
     * @return array<string, mixed>
     */
    public function toProblem(string $requestId): array
    {
        $problem = [
            'type' => $this->problemType(),
            'status' => $this->httpStatus,
            'code' => $this->errorCode,
            'title' => $this->getMessage(),
            'requestId' => $requestId,
        ];
        if ($this->errors !== []) {
            $problem['errors'] = $this->errors;
        }

        return $problem;
    }
}
