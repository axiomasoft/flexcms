<?php

declare(strict_types=1);

namespace Flex\Runtime\Bootstrap;

use Flex\Runtime\Observability\OtelPiiRedactor;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

/** The redactor validates each pattern when it builds its immutable lookup table. */
final class RedactionSection implements ConfigSection
{
    public function key(): string
    {
        return 'runtime.otel_pii';
    }

    public function settingsClass(): string
    {
        return OtelPiiRedactor::class;
    }

    public function compile(ConfigReader $config): OtelPiiRedactor
    {
        return new OtelPiiRedactor(
            extraSensitiveKeyPatterns: $config->stringList('extra_sensitive_key_patterns', []),
            extraValueDetectors: $config->stringMap('extra_value_detectors', []),
            preserveKeys: $config->stringList('preserve_keys', OtelPiiRedactor::DEFAULT_PRESERVE_KEYS),
            redactTenDigitTaxId: $config->bool('redact_ten_digit_tax_id', false),
        );
    }
}
