<?php

declare(strict_types=1);

namespace FlexCMS\Render\Themes;

use DomainException;
use FlexCMS\Render\Internal\PathGuard;

/** Materializes authoring tokens into the existing theme manifest contract. */
final class BuildTokens
{
    /** @param list<string> $directories
     * @param  list<string>  $allowedRoots
     * @return array<string, array{path: string, manifest: array<string, mixed>}>
     */
    public function handle(array $directories, array $allowedRoots): array
    {
        $themes = $locals = $paths = [];
        foreach ($directories as $directory) {
            $path = PathGuard::resolveWithinRoot($directory, 'theme.json', $allowedRoots);
            $manifest = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($manifest)) {
                throw new DomainException("invalid_theme_manifest:{$path}");
            }
            if (isset($manifest['parent']) && ! is_string($manifest['parent'])) {
                throw new DomainException("invalid_theme_parent:{$path}");
            }
            $key = $manifest['key'] ?? null;
            if (! is_string($key) || preg_match('/^[a-z0-9][a-z0-9_-]*$/D', $key) !== 1 || isset($themes[$key])) {
                throw new DomainException("invalid_or_duplicate_theme:{$path}");
            }
            $tokensPath = PathGuard::resolveWithinRoot($directory, 'tokens.json', $allowedRoots);
            $local = json_decode((string) file_get_contents($tokensPath), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($local)) {
                throw new DomainException("invalid_theme_tokens:{$tokensPath}");
            }
            foreach ($local as $name => $value) {
                // Local portable palette deliberately accepts only opaque RGB colours.
                if (preg_match('/^--site-[a-z0-9-]+$/D', (string) $name) !== 1
                    || ! is_string($value) || preg_match('/^#[0-9a-fA-F]{6}$/D', $value) !== 1) {
                    throw new DomainException("invalid_theme_token:{$tokensPath}:{$name}");
                }
            }
            /** @var array<string, mixed> $manifest */
            $themes[$key] = $manifest;
            $locals[$key] = $local;
            $paths[$key] = $path;
        }
        $result = [];
        ksort($themes, SORT_STRING);
        foreach ($themes as $key => $manifest) {
            try {
                $parent = BuildLayers::resolveSingleParent($key, $themes);
            } catch (DomainException $error) {
                throw new DomainException($error->getMessage().':'.$paths[$key], 0, $error);
            }
            $manifest['tokens'] = array_replace($parent === null ? [] : $locals[$parent], $locals[$key]);
            foreach (['--site-ink', '--site-accent', '--site-paper'] as $required) {
                if (! isset($manifest['tokens'][$required])) {
                    throw new DomainException("missing_theme_token:{$paths[$key]}:{$required}");
                }
            }
            ksort($manifest['tokens'], SORT_STRING);
            $result[$key] = ['path' => $paths[$key], 'manifest' => $manifest];
        }

        return $result;
    }

    /** @param list<string> $directories
     * @param  list<string>  $allowedRoots
     */
    public function verify(array $directories, array $allowedRoots): void
    {
        foreach ($this->handle($directories, $allowedRoots) as $theme) {
            $actual = json_decode((string) file_get_contents($theme['path']), true, flags: JSON_THROW_ON_ERROR);
            if ($actual !== $theme['manifest']) {
                throw new DomainException('stale_theme_tokens:'.$theme['path']);
            }
        }
    }
}
