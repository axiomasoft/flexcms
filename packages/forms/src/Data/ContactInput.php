<?php

declare(strict_types=1);

namespace Flex\Forms\Data;

use Flex\Forms\Exceptions\FormException;

final readonly class ContactInput
{
    private function __construct(public string $text, public string $reply) {}

    public static function parse(string $body, string $csrf, FormsOptions $options): self
    {
        parse_str($body, $input);
        $keys = array_keys($input);
        sort($keys);
        if ($keys !== ['_token', 'reply', 'text'] && $keys !== ['_hp', '_token', 'reply', 'text']) {
            throw new FormException('input', 422);
        }
        if (array_key_exists('_hp', $input) && (! is_string($input['_hp']) || trim($input['_hp']) !== '')) {
            throw new FormException('input', 422);
        }
        if (! is_string($input['_token']) || ! hash_equals($csrf, $input['_token'])) {
            throw new FormException('csrf', 419);
        }
        if (! is_string($input['text']) || trim($input['text']) === '' || strlen($input['text']) > 4000
            || ! mb_check_encoding($input['text'], 'UTF-8') || str_contains($input['text'], "\0")
            || ! is_string($input['reply']) || strlen($input['reply']) > 254
            || filter_var($input['reply'], FILTER_VALIDATE_EMAIL) === false
            || ! $options->allowsReply($input['reply'])) {
            throw new FormException('input', 422);
        }

        return new self($input['text'], $input['reply']);
    }
}
