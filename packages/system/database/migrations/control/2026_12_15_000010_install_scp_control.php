<?php

declare(strict_types=1);

use FlexCMS\Foundation\Context\Laravel\ScopeControlSchema;
use Packman\Schema\Laravel\PackmanMigration;

return new class extends PackmanMigration
{
    protected function hasTables(): bool
    {
        return false;
    }

    public function getConnection(): ?string
    {
        return 'control';
    }

    public function up(): void
    {
        $control = $this->db();

        if ($control->getDriverName() !== 'pgsql' || $control->getName() !== 'control') {
            throw new LogicException('invalid_control_connection');
        }

        ScopeControlSchema::install($control);
    }
};
