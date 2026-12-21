<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap\Data;

final readonly class DatabaseConnectionSpec
{
    public function __construct(
        public string $host,
        public int $port,
        public string $database,
        public string $username,
        public string $password,
        public string $marker,
        public string $sslMode = 'prefer',
    ) {}

    public function dsn(): string
    {
        return sprintf(
            'pgsql:host=%s;port=%d;dbname=%s;sslmode=%s',
            $this->host,
            $this->port,
            $this->database,
            $this->sslMode,
        );
    }

    /**
     * Non-secret reference for configuration pointer (no host password).
     *
     * @return array{marker: string, host: string, port: int, database: string, sslMode: string}
     */
    public function nonSecretBinding(): array
    {
        return [
            'marker' => $this->marker,
            'host' => $this->host,
            'port' => $this->port,
            'database' => $this->database,
            'sslMode' => $this->sslMode,
        ];
    }
}
