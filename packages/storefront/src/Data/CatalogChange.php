<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Data;

use FlexCMS\Sites\Denied;
use Illuminate\Support\Str;

final readonly class CatalogChange
{
    private function __construct(public string $key, public string $action, public array $fields) {}

    public static function from(array $input): self
    {
        $key = $input['key'] ?? null;
        $action = $input['action'] ?? null;
        unset($input['key'], $input['action']);
        $required = match ($action) {
            'create' => ['name', 'handle', 'sku_a', 'price_a', 'stock_a', 'sku_b', 'price_b', 'stock_b'],
            'save' => ['alias', 'price', 'stock'],
            'withdraw' => ['alias'],
            default => throw new Denied('catalog_input', 422),
        };
        if (! is_string($key) || ! Str::isUuid($key) || count($input) !== count($required)) {
            throw new Denied('catalog_input', 422);
        }
        foreach ($required as $field) {
            $value = $input[$field] ?? null;
            if (! is_string($value) && ! is_int($value)) {
                throw new Denied('catalog_input', 422);
            }
            $value = trim((string) $value);
            $valid = match ($field) {
                'name' => preg_match('/\A[^<>\p{Cc}]{1,120}\z/u', $value),
                'handle' => preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $value) && strlen($value) <= 48,
                'alias' => preg_match('/\A[a-z0-9-]{1,48}-[ab]\z/', $value),
                'sku_a', 'sku_b' => preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/', $value),
                'price', 'price_a', 'price_b' => preg_match('/\A[1-9][0-9]{0,8}\z/', $value),
                'stock', 'stock_a', 'stock_b' => preg_match('/\A(?:0|[1-9][0-9]{0,5})\z/', $value),
            };
            if (! $valid) {
                throw new Denied('catalog_input', 422);
            }
            $input[$field] = $value;
        }

        return new self(strtolower($key), $action, $input);
    }
}
