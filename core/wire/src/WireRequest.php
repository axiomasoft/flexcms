<?php

declare(strict_types=1);

namespace FlexCMS\Wire;

final readonly class WireRequest
{
    /** @param array<string, string|list<string>> $headers */
    public function __construct(
        public string $method,
        public string $path,
        public array $headers,
        public string $body,
    ) {}

    public function header(string $name): ?string
    {
        $result = null;
        foreach ($this->headers as $key => $value) {
            if (strcasecmp($key, $name) !== 0) {
                continue;
            }
            if ($result !== null || (is_array($value) && count($value) !== 1)) {
                throw new WireError('invalid_header', 400, 'Repeated Wire header.');
            }
            $result = is_array($value) ? $value[0] : $value;
        }

        return $result;
    }
}
