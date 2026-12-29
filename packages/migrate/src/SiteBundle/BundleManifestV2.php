<?php

declare(strict_types=1);

namespace FlexCMS\Migrate\SiteBundle;

use FlexCMS\Migrate\Exceptions\MigrateException;
use stdClass;

/**
 * Self-contained manifest v2.0 for graph `SiteBundle` archives.
 */
final readonly class BundleManifestV2
{
    public const string FORMAT = 'flexcms.site-bundle.v2';

    public const string BUNDLE_VERSION = '2.0';

    /** @var list<string> */
    public const array SECTIONS = [
        'blueprints',
        'documents',
        'revisions',
        'releases',
        'media',
        'routes',
        'forms',
        'settings',
    ];

    /**
     * @param  list<string>  $sections
     * @param  array<string, string>  $sectionDigests
     */
    public function __construct(
        public string $format,
        public string $bundleVersion,
        public string $sourceInstallationId,
        public string $sourceSiteId,
        public string $exportedAt,
        public array $sections,
        public array $sectionDigests,
        public bool $idRemappingRequired,
        public bool $verifyReferenceMultiset,
        public string $bundleDigest,
    ) {}

    /**
     * @param  array<string, string>  $sectionDigests
     */
    public static function create(
        string $sourceInstallationId,
        string $sourceSiteId,
        array $sectionDigests,
        ?string $exportedAt = null,
        bool $idRemappingRequired = true,
        bool $verifyReferenceMultiset = true,
    ): self {
        foreach (self::SECTIONS as $section) {
            $digest = $sectionDigests[$section] ?? null;
            if (! is_string($digest) || preg_match('/^[0-9a-f]{64}$/', $digest) !== 1) {
                throw new MigrateException(
                    'missing_section_digest',
                    422,
                    "Missing or invalid SHA-256 digest for section '{$section}'.",
                );
            }
        }

        $orderedDigests = [];
        foreach (self::SECTIONS as $section) {
            $orderedDigests[$section] = $sectionDigests[$section];
        }

        $ts = $exportedAt ?? gmdate('Y-m-d\TH:i:s\Z');
        $body = [
            'bundleVersion' => self::BUNDLE_VERSION,
            'exportedAt' => $ts,
            'format' => self::FORMAT,
            'idRemappingRequired' => $idRemappingRequired,
            'sectionDigests' => $orderedDigests,
            'sections' => self::SECTIONS,
            'sourceInstallationId' => $sourceInstallationId,
            'sourceSiteId' => $sourceSiteId,
            'verifyReferenceMultiset' => $verifyReferenceMultiset,
        ];

        $bundleDigest = hash('sha256', self::canonicalJson($body));

        return new self(
            format: self::FORMAT,
            bundleVersion: self::BUNDLE_VERSION,
            sourceInstallationId: $sourceInstallationId,
            sourceSiteId: $sourceSiteId,
            exportedAt: $ts,
            sections: self::SECTIONS,
            sectionDigests: $orderedDigests,
            idRemappingRequired: $idRemappingRequired,
            verifyReferenceMultiset: $verifyReferenceMultiset,
            bundleDigest: $bundleDigest,
        );
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $format = $data['format'] ?? null;
        if ($format !== self::FORMAT) {
            throw new MigrateException('unsupported_bundle_format', 422, 'Expected bundle format '.self::FORMAT.'.');
        }

        $version = $data['bundleVersion'] ?? null;
        if ($version !== self::BUNDLE_VERSION) {
            throw new MigrateException('unsupported_bundle_version', 422, 'Expected bundleVersion '.self::BUNDLE_VERSION.'.');
        }

        $rawSections = $data['sections'] ?? null;
        if (! is_array($rawSections)) {
            throw new MigrateException('invalid_bundle_sections', 422, 'Manifest sections must be a list.');
        }
        $sections = array_values(array_map('strval', $rawSections));
        if ($sections !== self::SECTIONS) {
            throw new MigrateException('invalid_bundle_sections', 422, 'Manifest sections do not match v2.0 contract.');
        }

        $rawDigests = $data['sectionDigests'] ?? null;
        if (! is_array($rawDigests)) {
            throw new MigrateException('invalid_section_digests', 422, 'Manifest sectionDigests must be an object.');
        }

        $digests = [];
        foreach (self::SECTIONS as $section) {
            $d = $rawDigests[$section] ?? null;
            if (! is_string($d) || preg_match('/^[0-9a-f]{64}$/', $d) !== 1) {
                throw new MigrateException('invalid_section_digest', 422, "Invalid SHA-256 digest for section '{$section}'.");
            }
            $digests[$section] = $d;
        }

        $sourceInstall = is_string($data['sourceInstallationId'] ?? null) ? $data['sourceInstallationId'] : '';
        $sourceSite = is_string($data['sourceSiteId'] ?? null) ? $data['sourceSiteId'] : '';
        $exportedAt = is_string($data['exportedAt'] ?? null) ? $data['exportedAt'] : '';
        $idRemap = (bool) ($data['idRemappingRequired'] ?? true);
        $verifyRefs = (bool) ($data['verifyReferenceMultiset'] ?? true);

        $computed = self::create(
            sourceInstallationId: $sourceInstall,
            sourceSiteId: $sourceSite,
            sectionDigests: $digests,
            exportedAt: $exportedAt,
            idRemappingRequired: $idRemap,
            verifyReferenceMultiset: $verifyRefs,
        );

        $declared = $data['bundleDigest'] ?? null;
        if (is_string($declared) && $declared !== '' && ! hash_equals($computed->bundleDigest, $declared)) {
            throw new MigrateException('bundle_digest_mismatch', 422, 'Manifest bundleDigest does not match canonical manifest contents.');
        }

        return $computed;
    }

    public function verifySection(string $section, string $canonicalJson): void
    {
        $expected = $this->sectionDigests[$section] ?? null;
        if ($expected === null) {
            throw new MigrateException('unknown_section', 422, "Unknown bundle section '{$section}'.");
        }
        $actual = hash('sha256', $canonicalJson);
        if (! hash_equals($expected, $actual)) {
            throw new MigrateException(
                'section_digest_mismatch',
                422,
                "SHA-256 digest mismatch for section '{$section}'.",
                ['section' => $section, 'expected' => $expected, 'actual' => $actual],
            );
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'format' => $this->format,
            'bundleVersion' => $this->bundleVersion,
            'sourceInstallationId' => $this->sourceInstallationId,
            'sourceSiteId' => $this->sourceSiteId,
            'exportedAt' => $this->exportedAt,
            'sections' => $this->sections,
            'sectionDigests' => $this->sectionDigests,
            'idRemappingRequired' => $this->idRemappingRequired,
            'verifyReferenceMultiset' => $this->verifyReferenceMultiset,
            'bundleDigest' => $this->bundleDigest,
        ];
    }

    public function toJson(): string
    {
        return json_encode(
            $this->toArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        )."\n";
    }

    public static function canonicalJson(mixed $value): string
    {
        return json_encode(
            self::normalize($value),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    private static function normalize(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            return $value;
        }
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::normalize($item), $value);
        }
        ksort($value, SORT_STRING);
        $out = [];
        foreach ($value as $k => $v) {
            $out[(string) $k] = self::normalize($v);
        }

        return $out;
    }
}
