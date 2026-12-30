<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Settings;

use InvalidArgumentException;

/**
 * Declarative setting contributed by a module (SDK contract), validated by JSON Schema Draft 2020-12.
 *
 * Secret settings are never client-visible (never returned in DTO/MCP/logs).
 */
final readonly class SettingDefinition
{
    private const string KEY_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*){1,4}$/D';

    /**
     * @param  array<string, mixed>  $jsonSchema202012  JSON Schema Draft 2020-12 object
     *
     * @throws InvalidArgumentException when the key, schema, level range or secrecy invariant is violated
     */
    public function __construct(
        public string $key,
        public array $jsonSchema202012,
        public mixed $defaultValue,
        public SettingsScopeLevel $minEditableLevel = SettingsScopeLevel::ACCOUNT,
        public SettingsScopeLevel $maxOverrideLevel = SettingsScopeLevel::USER,
        public bool $secret = false,
        public bool $clientVisible = true,
    ) {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'SettingDefinition key "%s" must be a dotted lowercase snake_case key with 2..5 segments.',
                $key,
            ));
        }

        self::assertStringKeyed($jsonSchema202012);

        if ($minEditableLevel->value > $maxOverrideLevel->value) {
            throw new InvalidArgumentException(sprintf(
                'SettingDefinition minEditableLevel %s must not be below maxOverrideLevel %s.',
                $minEditableLevel->name,
                $maxOverrideLevel->name,
            ));
        }

        if ($secret && $clientVisible) {
            throw new InvalidArgumentException('SettingDefinition secret settings must not be clientVisible.');
        }
    }

    /**
     * Runtime guard: the JSON Schema must be a JSON object (string keys only).
     *
     * @param  array<mixed>  $schema
     */
    private static function assertStringKeyed(array $schema): void
    {
        foreach (array_keys($schema) as $keyword) {
            if (! is_string($keyword)) {
                throw new InvalidArgumentException('SettingDefinition jsonSchema202012 must be a string-keyed JSON Schema object.');
            }
        }
    }
}
