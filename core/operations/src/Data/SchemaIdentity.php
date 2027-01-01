<?php

declare(strict_types=1);

namespace Flex\Operations\Data;

use Packman\Config\Laravel\ConfigurationValidator;

final readonly class SchemaIdentity
{
    private function __construct(public string $connection, public string $driver, public string $database) {}

    public static function parse(ConfigurationValidator $validator, string $scope, mixed $raw): self
    {
        $path = "flex-operations.schema.$scope";
        $fields = ['connection', 'driver', 'database'];
        $values = is_array($raw) ? $raw : [];
        $validator->rejectUnknownKeys($values, $fields, $path);
        $read = static function (string $field) use ($values, $validator, $path): string {
            $value = $values[$field] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }

            $validator->add("$path.$field", 'a non-empty string is required');

            return '';
        };

        return new self($read('connection'), $read('driver'), $read('database'));
    }
}
