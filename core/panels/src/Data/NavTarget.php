<?php

declare(strict_types=1);

namespace Flex\Panels\Data;

use InvalidArgumentException;

/**
 * Lazy declarative navigation target.
 * NEVER calls `getRouteName()` or `getUrl()` during construction, registration, or offline compilation.
 */
final readonly class NavTarget
{
    public const string KIND_PAGE = 'page';

    public const string KIND_ROUTE = 'route';

    public const string KIND_URL = 'url';

    public const string KIND_SPA = 'spa';

    /**
     * @param  array<string, bool|float|int|string>  $parameters
     */
    public function __construct(
        public string $kind,
        public string $target,
        public array $parameters = [],
    ) {
        if (! in_array($kind, [self::KIND_PAGE, self::KIND_ROUTE, self::KIND_URL, self::KIND_SPA], true)) {
            throw new InvalidArgumentException(sprintf('Unsupported NavTarget kind [%s].', $kind));
        }

        if (trim($target) === '') {
            throw new InvalidArgumentException('NavTarget target must be a non-empty string.');
        }
    }

    /**
     * @param  class-string  $pageClass
     * @param  array<string, bool|float|int|string>  $parameters
     */
    public static function page(string $pageClass, array $parameters = []): self
    {
        return new self(self::KIND_PAGE, $pageClass, $parameters);
    }

    /**
     * @param  array<string, bool|float|int|string>  $parameters
     */
    public static function route(string $routeName, array $parameters = []): self
    {
        return new self(self::KIND_ROUTE, $routeName, $parameters);
    }

    public static function url(string $url): self
    {
        return new self(self::KIND_URL, $url);
    }

    public static function spa(string $path): self
    {
        return new self(self::KIND_SPA, $path);
    }

    /**
     * Lazily resolves the URL at render time only.
     */
    public function resolveUrl(?string $panelId = null): ?string
    {
        if ($this->kind === self::KIND_URL || $this->kind === self::KIND_SPA) {
            return $this->target;
        }

        if ($this->kind === self::KIND_ROUTE) {
            if (function_exists('route') && function_exists('app') && app()->bound('url')) {
                return route($this->target, $this->parameters);
            }

            return null;
        }

        if (class_exists($this->target) && method_exists($this->target, 'getUrl')) {
            $url = $this->target::getUrl(parameters: $this->parameters, panel: $panelId);

            return is_string($url) ? $url : null;
        }

        return null;
    }

    /** Whether the signed-in user may open a page or resource target; other kinds guard themselves on request. */
    public function isAccessible(): bool
    {
        if ($this->kind !== self::KIND_PAGE) {
            return true;
        }

        return class_exists($this->target)
            && (! method_exists($this->target, 'canAccess') || (bool) $this->target::canAccess());
    }

    public function isActive(?string $panelId = null): bool
    {
        if ($this->kind === self::KIND_ROUTE) {
            return request()->routeIs($this->target);
        }

        $url = $this->resolveUrl($panelId);

        return $url !== null && request()->is(ltrim((string) parse_url($url, PHP_URL_PATH), '/'));
    }

    /**
     * @return array{kind: string, target: string, parameters: array<string, bool|float|int|string>}
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'target' => $this->target,
            'parameters' => $this->parameters,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $kind = $data['kind'] ?? null;
        $target = $data['target'] ?? null;

        if (! is_string($kind) || ! is_string($target)) {
            throw new InvalidArgumentException('NavTarget array requires string kind and target.');
        }

        /** @var array<string, bool|float|int|string> $parameters */
        $parameters = [];
        if (isset($data['parameters']) && is_array($data['parameters'])) {
            foreach ($data['parameters'] as $key => $value) {
                if (is_string($key) && (is_bool($value) || is_float($value) || is_int($value) || is_string($value))) {
                    $parameters[$key] = $value;
                }
            }
        }

        return new self($kind, $target, $parameters);
    }
}
