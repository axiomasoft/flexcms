<?php

declare(strict_types=1);

namespace Flex\Bundle\Console;

use Flex\Access\Principal as AccessPrincipal;
use Flex\Bundle\SiteBundle\SiteBundleImporter;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Console\Command;

/**
 * Imports (or dry-run verifies) a SHA-256-verified SiteBundle v2.0 archive into the active site.
 */
final class BundleImportCommand extends Command
{
    protected $signature = 'flex:bundle:import
        {archive : Path to SiteBundle v2.0 .zip archive}
        {--actor= : Staff actor UUID recorded on the import job (defaults to explicit system principal)}
        {--job= : Resume an existing import job UUID}
        {--dry-run : Verify manifest, section digests, and media blob SHA-256 without writing to the database}
        {--json : Emit machine-readable JSON summary}';

    protected $description = 'Imports or dry-run verifies a SiteBundle v2.0 archive into the active site.';

    public function handle(SiteBundleImporter $importer): int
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
        $actor = is_string($rawActor) && trim($rawActor) !== ''
            ? AccessPrincipal::staff(trim($rawActor), $ctx->tenantId)
            : AccessPrincipal::system('bundle-import', $ctx->tenantId);
        $rawJob = $this->option('job');
        $jobId = is_string($rawJob) && trim($rawJob) !== '' ? trim($rawJob) : null;
        $report = $importer->importFromArchive($ctx, $actor, $archivePath, $jobId);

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

    private function failWith(string $message): int
    {
        if ($this->option('json') === true) {
            $this->output->writeln(json_encode(['ok' => false, 'error' => $message], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } else {
            $this->error($message);
        }

        return self::FAILURE;
    }
}
