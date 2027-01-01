<?php

declare(strict_types=1);

namespace Flex\Dam\Internal\Support;

use Flex\Dam\Enums\ImageDriver;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

/** @internal */
#[Internal]
final class ProcessingSection implements ConfigSection
{
    public function key(): string
    {
        return 'flex-media.processing';
    }

    public function settingsClass(): string
    {
        return ProcessingOptions::class;
    }

    public function compile(ConfigReader $config): ProcessingOptions
    {
        $driver = ImageDriver::from($config->oneOf('driver', ImageDriver::Gd->value, array_column(ImageDriver::cases(), 'value')));
        $proxy = $config->stringMap('imgproxy', []);
        if (array_diff(array_keys($proxy), ['base_url', 'key_hex', 'salt_hex']) !== []) {
            $config->fail('imgproxy', 'only base_url, key_hex and salt_hex are supported');
        }
        if ($driver === ImageDriver::Imgproxy || $proxy !== []) {
            if (filter_var($proxy['base_url'] ?? '', FILTER_VALIDATE_URL) === false
                || ! in_array(parse_url($proxy['base_url'] ?? '', PHP_URL_SCHEME), ['http', 'https'], true)) {
                $config->fail('imgproxy.base_url', 'requires an HTTP or HTTPS URL');
            }
            foreach (['key_hex', 'salt_hex'] as $name) {
                if (preg_match('/\A(?:[a-fA-F0-9]{2})+\z/D', $proxy[$name] ?? '') !== 1) {
                    $config->fail("imgproxy.$name", 'requires hexadecimal bytes');
                }
            }
        }

        return new ProcessingOptions(
            $driver, $config->string('vips_binary', 'vips'),
            $proxy['base_url'] ?? '', $proxy['key_hex'] ?? '', $proxy['salt_hex'] ?? '',
        );
    }
}
