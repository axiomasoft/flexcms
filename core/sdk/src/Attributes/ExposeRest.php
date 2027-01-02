<?php

declare(strict_types=1);

namespace Flex\Sdk\Attributes;

use Attribute;
use InvalidArgumentException;

/**
 * Exposes an operation on the public REST surface of its cell.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ExposeRest
{
    private const string PATH_PATTERN = '/^\/[A-Za-z0-9._~{}\-]+(\/[A-Za-z0-9._~{}\-]+)*$/D';

    private const string MIDDLEWARE_PATTERN = '/^[A-Za-z][A-Za-z0-9_.:,\\\\-]*$/D';

    /**
     * @param  string|null  $version  Defaults to the version of the operation.
     * @param  list<string>  $middleware
     *
     * @throws InvalidArgumentException when the exposure violates the REST contract
     */
    public function __construct(
        public HttpMethod $method,
        public string $path,
        public ?string $version = null,
        public int $successStatus = 200,
        public array $middleware = [],
    ) {
        if (! str_starts_with($path, '/')) {
            throw new InvalidArgumentException(sprintf('ExposeRest path "%s" must start with "/".', $path));
        }

        if (str_starts_with($path, '/internal/') || $path === '/internal') {
            throw new InvalidArgumentException(sprintf(
                'ExposeRest path "%s" must not live under /internal/ (reserved for signed Wire).',
                $path,
            ));
        }

        if (str_contains($path, '/operations/invoke')) {
            throw new InvalidArgumentException('ExposeRest must not use a blind /operations/invoke endpoint.');
        }

        if (preg_match(self::PATH_PATTERN, $path) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'ExposeRest path "%s" contains empty segments, a trailing slash or forbidden characters.',
                $path,
            ));
        }

        if ($version !== null && preg_match(Operation::VERSION_PATTERN, $version) !== 1) {
            throw new InvalidArgumentException(sprintf('ExposeRest version "%s" must look like "v1".', $version));
        }

        if ($successStatus < 200 || $successStatus > 299) {
            throw new InvalidArgumentException(sprintf(
                'ExposeRest successStatus %d must be within 200..299.',
                $successStatus,
            ));
        }

        foreach (explode('/', ltrim($path, '/')) as $segment) {
            if ($segment === '.' || $segment === '..') {
                throw new InvalidArgumentException('REST paths cannot contain traversal segments.');
            }
        }

        self::assertMiddleware($middleware);
    }

    public function forOperation(Operation $operation): self
    {
        return new self(
            method: $this->method,
            path: $this->path,
            version: $this->version ?? $operation->version,
            successStatus: $this->successStatus,
            middleware: $this->middleware,
        );
    }

    /**
     * Runtime guard: attribute arguments bypass static typing, so the list shape is re-checked.
     *
     * @param  array<mixed>  $middleware
     */
    private static function assertMiddleware(array $middleware): void
    {
        if (! array_is_list($middleware)) {
            throw new InvalidArgumentException('ExposeRest middleware must be a list.');
        }

        foreach ($middleware as $entry) {
            if (! is_string($entry) || preg_match(self::MIDDLEWARE_PATTERN, $entry) !== 1) {
                throw new InvalidArgumentException('ExposeRest middleware entries must be non-empty alias or class strings.');
            }
        }
    }
}
