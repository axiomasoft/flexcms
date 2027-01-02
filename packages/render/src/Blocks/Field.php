<?php

declare(strict_types=1);

namespace Flex\Render\Blocks;

/** One editable value of a block. It may stay empty until required() or default() is called. */
final readonly class Field
{
    /** @param array<string, mixed> $spec */
    private function __construct(
        public string $name,
        public array $spec,
    ) {}

    public static function text(string $name, int $max): self
    {
        return self::optional($name, ['type' => 'text', 'max' => $max]);
    }

    public static function richText(string $name, int $max): self
    {
        return self::optional($name, ['type' => 'richtext', 'max' => $max]);
    }

    public static function integer(string $name, int $min, int $max): self
    {
        return self::optional($name, ['type' => 'integer', 'min' => $min, 'max' => $max]);
    }

    public static function boolean(string $name): self
    {
        return self::optional($name, ['type' => 'boolean']);
    }

    /** @param non-empty-list<string> $values */
    public static function choice(string $name, array $values): self
    {
        return self::optional($name, ['type' => 'choice', 'values' => $values]);
    }

    public static function url(string $name): self
    {
        return self::optional($name, ['type' => 'url']);
    }

    public static function link(string $name): self
    {
        return self::optional($name, ['type' => 'link']);
    }

    public static function image(string $name): self
    {
        return self::optional($name, ['type' => 'image-use']);
    }

    public static function list(string $name, int $max): self
    {
        return self::optional($name, ['type' => 'list', 'maxItems' => $max]);
    }

    public function required(): self
    {
        return $this->with(['nullable' => null, 'required' => true]);
    }

    /** The editor starts with this value, so a template always receives one. */
    public function default(string|int|bool $value): self
    {
        return $this->with(['nullable' => null, 'default' => $value]);
    }

    /** Limits who may set the value, for example the page alone or the page and the theme. */
    public function layers(string ...$layers): self
    {
        return $this->with(['allowedLayers' => array_values($layers)]);
    }

    public function alwaysPresent(): bool
    {
        return ! isset($this->spec['nullable']);
    }

    /** @param array<string, mixed> $spec */
    private static function optional(string $name, array $spec): self
    {
        return new self($name, $spec + ['nullable' => true]);
    }

    /** @param array<string, mixed> $changes */
    private function with(array $changes): self
    {
        return new self($this->name, array_filter(array_replace($this->spec, $changes), static fn (mixed $value): bool => $value !== null));
    }
}
