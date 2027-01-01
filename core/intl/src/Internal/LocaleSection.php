<?php

declare(strict_types=1);

namespace Flex\Intl\Internal;

use Flex\Intl\Locale\Data\LocalePolicy;
use Flex\Intl\Locale\Exceptions\InvalidLocaleException;
use Flex\Intl\Locale\Internal\Bcp47Validator;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class LocaleSection implements ConfigSection
{
    public function key(): string
    {
        return 'flex-intl.locale';
    }

    public function settingsClass(): string
    {
        return LocaleOptions::class;
    }

    public function compile(ConfigReader $config): LocaleOptions
    {
        $length = $config->int('max_tag_length', 128, 1, PHP_INT_MAX);
        $limit = $config->int('max_supported_tags', 100, 1, PHP_INT_MAX);
        $tags = $config->stringList('supported_tags', ['en', 'en-US', 'ru', 'ru-RU']);
        $allowParent = $config->bool('allow_parent', true);

        // Canonicalize the allowlist before looking up an application or fallback tag.
        // Only a fully validated policy can escape the configuration compiler.
        $syntax = new Bcp47Validator([], $length);
        $supported = [];
        foreach ($tags as $tag) {
            try {
                $supported[] = $syntax->canonicalizeTag($tag);
            } catch (InvalidLocaleException $error) {
                $config->fail('supported_tags', $error->getMessage());
            }
        }
        $supported = array_values(array_unique($supported));
        if ($supported === [] || count($supported) > $limit) {
            $config->fail('supported_tags', 'expected between one and max_supported_tags distinct locales');
        }

        $validator = new Bcp47Validator($supported, $length);
        $appTag = $this->validate($config, $validator, 'app_tag', $config->string('app_tag', 'en'));
        $fallback = [];
        foreach ($config->stringList('explicit_fallback_tags', ['en']) as $tag) {
            $fallback[] = $this->validate($config, $validator, 'explicit_fallback_tags', $tag);
        }
        $fallback = array_values(array_unique($fallback));
        $hash = hash('sha256', json_encode([
            'supportedTags' => $supported,
            'appTag' => $appTag,
            'explicitFallbackTags' => $fallback,
            'allowParent' => $allowParent,
        ], JSON_THROW_ON_ERROR));

        return new LocaleOptions(new LocalePolicy($supported, $appTag, $fallback, $allowParent, $hash), $length);
    }

    private function validate(ConfigReader $config, Bcp47Validator $validator, string $key, string $tag): string
    {
        try {
            return $validator->validate($tag);
        } catch (InvalidLocaleException $error) {
            $config->fail($key, $error->getMessage());

            return '';
        }
    }
}
