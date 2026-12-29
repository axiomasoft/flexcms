<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Services;

use Chatom\Attachments\Internal\Settings\AttachmentSettings;
use Chatom\Diagnostics\Contracts\HealthCheck;
use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Diagnostics\Enums\Severity;
use Chatom\Spaces\Space;
use Illuminate\Support\Facades\Storage;
use Packman\Attributes\Internal;
use Throwable;

#[Internal]
final readonly class AttachmentsSignedUrlCheck implements HealthCheck
{
    public function __construct(private AttachmentSettings $settings) {}

    public function code(): string
    {
        return 'attachments.signed-url';
    }

    public function slice(Space $space): array
    {
        try {
            $signed = Storage::disk($this->settings->disk)->providesTemporaryUrls();
        } catch (Throwable) {
            $signed = false;
        }

        return [$signed ? [] : [new DoctorFinding(
            code: 'ATTACHMENTS-SIGNED-URL-001',
            severity: Severity::Warning,
            slice: $this->code(),
            message: 'The attachment disk cannot provide signed temporary URLs.',
            remediation: 'Configure a disk supporting temporary URLs when expiring access is required.',
        )], ['signed_urls' => $signed]];
    }
}
