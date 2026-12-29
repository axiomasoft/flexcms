<?php

declare(strict_types=1);

namespace FlexStore\Core\Data;

use FlexStore\Core\Exceptions\StoreDenied;
use Illuminate\Support\Str;

final readonly class CatalogChange
{
    /**
     * @param  array<string, string>  $fields
     */
    private function __construct(public string $key, public string $action, public array $fields) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public static function from(array $input): self
    {
        $key = $input['key'] ?? null;
        $action = $input['action'] ?? null;
        unset($input['key'], $input['action']);
        $required = match ($action) {
            'create' => ['name', 'handle', 'sku_a', 'price_a', 'stock_a', 'sku_b', 'price_b', 'stock_b'],
            'save' => ['alias', 'price', 'stock'],
            'withdraw' => ['alias'],
            default => throw new StoreDenied('catalog_input', 422),
        };
        if (! is_string($key) || ! Str::isUuid($key) || count($input) !== count($required)) {
            throw new StoreDenied('catalog_input', 422);
        }
        $normalized = [];
        foreach ($required as $field) {
            $value = $input[$field] ?? null;
            if (! is_string($value) && ! is_int($value)) {
                throw new StoreDenied('catalog_input', 422);
            }
            $value = trim((string) $value);
            $valid = match ($field) {
                'name' => preg_match('/\A[^<>\p{Cc}]{1,120}\z/u', $value) === 1,
                'handle' => preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $value) === 1 && strlen($value) <= 48,
                'alias' => preg_match('/\A[a-z0-9-]{1,48}-[ab]\z/', $value) === 1,
                'sku_a', 'sku_b' => preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/', $value) === 1,
                'price', 'price_a', 'price_b' => preg_match('/\A[1-9][0-9]{0,8}\z/', $value) === 1,
                'stock', 'stock_a', 'stock_b' => preg_match('/\A(?:0|[1-9][0-9]{0,5})\z/', $value) === 1,
            };
            if (! $valid) {
                throw new StoreDenied('catalog_input', 422);
            }
            $normalized[$field] = $value;
        }

        return new self(strtolower($key), $action, $normalized);
    }
}
