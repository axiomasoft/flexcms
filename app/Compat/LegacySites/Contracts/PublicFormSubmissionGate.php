<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Contracts;

/**
 * Marker/capability contract allowing guest form submissions when a form
 * presenter module is registered, without Sites importing Publication.
 */
interface PublicFormSubmissionGate
{
    public function allowsSubmissions(): bool;
}
