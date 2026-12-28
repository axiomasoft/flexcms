<?php

declare(strict_types=1);

namespace Tests\Support;

use FlexCMS\Sites\Denied;

final readonly class PointSelection
{
    private function __construct(public array $ids) {}

    public static function validated(array $input, array $parameters = []): self
    {
        if (array_keys($input) !== ['ids'] || $parameters !== [] || ! is_string($input['ids'])) {
            throw new Denied('invalid_input', 422);
        }
        $ids = explode(',', $input['ids']);
        if (count($ids) > 24 || ! array_all($ids, static fn (string $id) => ctype_alnum($id))) {
            throw new Denied('invalid_input', 422);
        }

        return new self(array_values(array_unique($ids)));
    }
}
