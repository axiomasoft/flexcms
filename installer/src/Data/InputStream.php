<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap\Data;

final class InputStream
{
    private int $cursor = 0;

    /**
     * @param  list<string>|null  $interactiveLines
     */
    public function __construct(
        private readonly ?string $rawStdin = null,
        private readonly ?array $interactiveLines = null,
        private readonly bool $interactive = false,
    ) {}

    public static function fromJsonStdin(string $json): self
    {
        return new self(rawStdin: $json, interactiveLines: null, interactive: false);
    }

    /**
     * @param  list<string>  $lines
     */
    public static function fromInteractiveLines(array $lines): self
    {
        return new self(rawStdin: null, interactiveLines: $lines, interactive: true);
    }

    public static function fromRealStdin(): self
    {
        $isTty = function_exists('posix_isatty') && defined('STDIN') && @posix_isatty(STDIN);
        if ($isTty) {
            return new self(rawStdin: null, interactiveLines: null, interactive: true);
        }
        $raw = defined('STDIN') ? (string) stream_get_contents(STDIN) : '';

        return new self(rawStdin: $raw, interactiveLines: null, interactive: false);
    }

    public function isInteractive(): bool
    {
        return $this->interactive;
    }

    public function readAll(): string
    {
        return $this->rawStdin ?? '';
    }

    public function prompt(string $label, ?string $default = null): string
    {
        if ($this->interactiveLines !== null) {
            $line = $this->interactiveLines[$this->cursor] ?? '';
            $this->cursor++;
            $trimmed = trim($line);

            return $trimmed !== '' ? $trimmed : ($default ?? '');
        }

        if (defined('STDERR')) {
            $suffix = $default !== null && $default !== '' ? " [{$default}]" : '';
            fwrite(STDERR, $label.$suffix.': ');
        }
        $line = defined('STDIN') ? fgets(STDIN) : false;
        $trimmed = $line === false ? '' : trim($line);

        return $trimmed !== '' ? $trimmed : ($default ?? '');
    }
}
