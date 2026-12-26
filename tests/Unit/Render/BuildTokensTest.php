<?php

declare(strict_types=1);

namespace Tests\Unit\Render;

use DomainException;
use FlexCMS\Render\Themes\BuildTokens;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(BuildTokens::class)]
final class BuildTokensTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/flexcms_tokens_'.bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    public function test_merges_parent_and_child_tokens_and_verifies_current_manifest(): void
    {
        $parentDir = $this->writeTheme('base', ['key' => 'base'], [
            '--site-ink' => '#111111',
            '--site-accent' => '#2255ff',
            '--site-paper' => '#ffffff',
        ]);
        $childDir = $this->writeTheme('child', ['key' => 'child', 'parent' => 'base'], [
            '--site-accent' => '#ff4400',
        ]);

        $builder = new BuildTokens;
        $result = $builder->handle([$childDir, $parentDir], [$this->tmpDir]);

        self::assertSame(['base', 'child'], array_keys($result));
        self::assertSame([
            '--site-accent' => '#ff4400',
            '--site-ink' => '#111111',
            '--site-paper' => '#ffffff',
        ], $result['child']['manifest']['tokens']);

        // Current manifest is stale before writing tokens into theme.json
        $this->assertThrowsPrefix('stale_theme_tokens:', fn () => $builder->verify([$parentDir, $childDir], [$this->tmpDir]));

        // After materializing tokens, verify() succeeds
        foreach ($result as $entry) {
            file_put_contents($entry['path'], json_encode($entry['manifest'], JSON_THROW_ON_ERROR));
        }
        $builder->verify([$parentDir, $childDir], [$this->tmpDir]);
        self::addToAssertionCount(1);
    }

    public function test_rejects_invalid_token_name_color_missing_required_and_duplicate_themes(): void
    {
        $badName = $this->writeTheme('bad-name', ['key' => 'bad-name'], ['--other' => '#111111']);
        $this->assertThrowsPrefix('invalid_theme_token:', fn (): array => (new BuildTokens)->handle([$badName], [$this->tmpDir]));

        $badColor = $this->writeTheme('bad-color', ['key' => 'bad-color'], ['--site-ink' => '#fff']);
        $this->assertThrowsPrefix('invalid_theme_token:', fn (): array => (new BuildTokens)->handle([$badColor], [$this->tmpDir]));

        $missingReq = $this->writeTheme('missing-req', ['key' => 'missing-req'], ['--site-ink' => '#111111']);
        $this->assertThrowsPrefix('missing_theme_token:', fn (): array => (new BuildTokens)->handle([$missingReq], [$this->tmpDir]));

        $dupA = $this->writeTheme('dup-a', ['key' => 'dup'], ['--site-ink' => '#111111', '--site-accent' => '#222222', '--site-paper' => '#ffffff']);
        $dupB = $this->writeTheme('dup-b', ['key' => 'dup'], ['--site-ink' => '#111111', '--site-accent' => '#222222', '--site-paper' => '#ffffff']);
        $this->assertThrowsPrefix('invalid_or_duplicate_theme:', fn (): array => (new BuildTokens)->handle([$dupA, $dupB], [$this->tmpDir]));
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  array<string, string>  $tokens
     */
    private function writeTheme(string $dirName, array $manifest, array $tokens): string
    {
        $dir = $this->tmpDir.'/'.$dirName;
        mkdir($dir, 0700, true);
        file_put_contents($dir.'/theme.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        file_put_contents($dir.'/tokens.json', json_encode($tokens, JSON_THROW_ON_ERROR));

        return $dir;
    }

    /**
     * @param  non-empty-string  $prefix
     * @param  callable(): mixed  $fn
     */
    private function assertThrowsPrefix(string $prefix, callable $fn): void
    {
        try {
            $fn();
            self::fail("Expected DomainException starting with '{$prefix}'.");
        } catch (DomainException $e) {
            self::assertStringStartsWith($prefix, $e->getMessage());
        }
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $entries = @scandir($dir);
        if (! is_array($entries)) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir.'/'.$entry;
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->removeDir($path);
            }
        }
        @rmdir($dir);
    }
}
