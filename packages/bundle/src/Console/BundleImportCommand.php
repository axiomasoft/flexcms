<?php

declare(strict_types=1);

namespace Flex\Bundle\Console;

use Flex\Access\Contracts\StaffPrincipal;
use Flex\Bundle\Exceptions\BundleException;
use Flex\Bundle\SiteBundle\SiteBundleImporter;
use Flex\Foundation\Context\Contracts\StaffPrincipalLookup;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Imports (or dry-run verifies) a SHA-256-verified SiteBundle v2.0 archive into the active site.
 */
final class BundleImportCommand extends Command
{
    protected $signature = 'flex:bundle:import
        {archive : Path to SiteBundle v2.0 .zip archive}
        {--actor= : Active staff UUID for the target site}
        {--approved-digest= : Independently approved digest for publication at this site}
        {--job= : Resume an existing import job UUID}
        {--dry-run : Verify manifest, section digests, and media blob SHA-256 without writing to the database}
        {--json : Emit machine-readable JSON summary}';

    protected $description = 'Imports or dry-run verifies a SiteBundle v2.0 archive into the active site.';

    public function handle(SiteBundleImporter $importer, StaffPrincipalLookup $staff): int
    {
        try {
            return $this->runImport($importer, $staff);
        } catch (BundleException $failure) {
            return $this->failWith($failure->getMessage(), $failure->errorCode);
        }
    }

    private function runImport(SiteBundleImporter $importer, StaffPrincipalLookup $staff): int
    {
        $archivePath = trim($this->argument('archive'));
        if ($archivePath === '' || ! is_file($archivePath)) {
            return $this->failWith("SiteBundle archive not found: {$archivePath}");
        }

        if ($this->option('dry-run') === true) {
            $verified = $importer->verifyArchive($archivePath);
            $payload = [
                'ok' => true,
                'dryRun' => true,
                'archivePath' => $archivePath,
                'bundleDigest' => $verified['manifest']->bundleDigest,
                'bundleVersion' => $verified['manifest']->bundleVersion,
                'sectionCounts' => $verified['sectionCounts'],
                'blobCount' => $verified['blobCount'],
            ];
            if ($this->option('json') === true) {
                $this->output->writeln(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

                return self::SUCCESS;
            }
            $this->info("Verified SiteBundle v2 archive {$archivePath} (digest: {$verified['manifest']->bundleDigest})");

            return self::SUCCESS;
        }

        if (! $this->laravel->bound(ExecutionContext::class)) {
            return $this->failWith('ExecutionContext is not bound for the target site.');
        }

        $ctx = $this->laravel->make(ExecutionContext::class);
        $rawActor = $this->option('actor');
        $actor = is_string($rawActor) && Str::isUuid(trim($rawActor))
            ? $staff->findActiveById($ctx->installationId, trim($rawActor))
            : null;
        if (! $actor instanceof StaffPrincipal) {
            return $this->failWith('An active staff --actor is required.');
        }
        $rawJob = $this->option('job');
        $jobId = is_string($rawJob) && trim($rawJob) !== '' ? trim($rawJob) : null;
        if ($jobId !== null && ! Str::isUuid($jobId)) {
            return $this->failWith('Invalid --job UUID.');
        }
        $digest = $this->option('approved-digest');
        $report = $importer->importFromArchive($ctx, $actor, $archivePath, $jobId, approvedDigest: is_string($digest) ? $digest : null);

        $payload = [
            'ok' => true,
            'dryRun' => false,
            'jobId' => $report->jobId,
            'bundleDigest' => $report->bundleDigest,
            'blueprintsImported' => $report->blueprintsImported,
            'mediaFilesImported' => $report->mediaFilesImported,
            'documentsImported' => $report->documentsImported,
            'revisionsImported' => $report->revisionsImported,
            'placementsImported' => $report->placementsImported,
            'formsImported' => $report->formsImported,
            'redirectsImported' => $report->redirectsImported,
            'settingsImported' => $report->settingsImported,
            'releaseNo' => $report->releaseNo,
            'referenceMultisetVerified' => $report->referenceMultisetVerified,
        ];

        if ($this->option('json') === true) {
            $this->output->writeln(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->info("Imported SiteBundle v2 archive {$archivePath} (documents: {$report->documentsImported}, release: ".($report->releaseNo ?? 'none').')');

        return self::SUCCESS;
    }

    private function failWith(string $message, string $code = 'invalid_import_command'): int
    {
        if ($this->option('json') === true) {
            $this->output->writeln(json_encode(['ok' => false, 'error' => $message, 'code' => $code], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } else {
            $this->error($message);
        }

        return self::FAILURE;
    }
}
