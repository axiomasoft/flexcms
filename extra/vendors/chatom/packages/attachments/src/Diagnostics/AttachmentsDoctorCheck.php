<?php

declare(strict_types=1);

namespace Chatom\Attachments\Diagnostics;

use Chatom\Attachments\Configuration\AttachmentsOptions;
use Illuminate\Support\Facades\Storage;
use Packman\Attributes\Internal;
use Packman\Doctor\Contracts\DoctorCheck;
use Packman\Doctor\Data\DoctorContext;
use Packman\Doctor\Data\DoctorFinding;
use Throwable;

/** Exposes attachments configuration and temporary-URL diagnostics to Packman DoctorChecks. */
#[Internal('Registered with Packman DoctorChecks by AttachmentsPlugin.')]
final readonly class AttachmentsDoctorCheck implements DoctorCheck
{
    public function __construct(private AttachmentsOptions $options) {}

    public function key(): string
    {
        return 'chatom-attachments';
    }

    public function title(): string
    {
        return 'Chatom Attachments';
    }

    /** @return list<DoctorFinding> */
    public function run(DoctorContext $context): array
    {
        $findings = [];

        if ($context->production && $this->options->unsafeUnbounded) {
            $findings[] = DoctorFinding::error(
                code: 'ATTACHMENTS-UNBOUNDED-001',
                message: 'Attachments unsafe_unbounded is enabled in production.',
                remediation: 'Set chatom-attachments.unsafe_unbounded to false.',
                slice: 'attachments.config',
            );
        }

        if (! $context->mayProbeStorage()) {
            return $findings === []
                ? [DoctorFinding::ok('ATTACHMENTS-CONFIG-OK', 'Attachments configuration passed static checks.', slice: 'attachments.config')]
                : $findings;
        }

        try {
            $signed = Storage::disk($this->options->disk)->providesTemporaryUrls();
        } catch (Throwable $exception) {
            $findings[] = DoctorFinding::error(
                code: 'ATTACHMENTS-DISK-001',
                message: 'Unable to probe attachment storage disk: '.$exception->getMessage(),
                remediation: 'Check chatom-attachments.disk against configured filesystems.disks.',
                slice: 'attachments.signed-url',
            );

            return $findings;
        }

        if (! $signed) {
            $findings[] = DoctorFinding::warning(
                code: 'ATTACHMENTS-SIGNED-URL-001',
                message: 'The attachment disk cannot provide signed temporary URLs.',
                remediation: 'Configure a disk supporting temporary URLs when expiring access is required.',
                evidence: ['signed_urls' => false],
                slice: 'attachments.signed-url',
            );
        }

        return $findings === []
            ? [DoctorFinding::ok('ATTACHMENTS-OK', 'Attachments storage and signed URL capabilities passed.', evidence: ['signed_urls' => true], slice: 'attachments.signed-url')]
            : $findings;
    }
}
