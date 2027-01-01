<?php

declare(strict_types=1);

use Flex\Content\Documents\CollectReferences;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\ImageUse;
use Flex\Content\Documents\InternalLink;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\Placement;
use Flex\Content\Documents\SectionBody;
use Flex\Content\Documents\Slot;
use Flex\Dam\Data\AssetRecord;
use Flex\Dam\Enums\AssetStatus;
use Flex\Dam\Enums\AssetVisibility;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\RouteContributions;
use Flex\Publication\Routes\CompileRoutes;
use Tenant\Enums\IsolationMode;

require __DIR__.'/../../vendor/autoload.php';

/** Bounded, append-only streams. manifest.json is written last. */
final class ProfileOutput
{
    private const int MIB = 1048576;

    /** @var array<string, resource> */
    private array $files = [];

    /** @var array<string, HashContext> */
    private array $hashes = [];

    /** @var array<string, array{rows: int, bytes: int}> */
    private array $stats = [];

    private int $bytes = 0;

    private int $nextCheck = 0;

    public function __construct(private readonly string $path, private readonly int $budget)
    {
        if (file_exists($path) || is_link($path) || ! mkdir($path, 0700)) {
            throw new RuntimeException("Refusing to overwrite {$path}");
        }
    }

    /** @param array<string, mixed>|AssetRecord $row */
    public function append(string $stream, array|AssetRecord $row): void
    {
        $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        $size = strlen($line);
        if ($this->bytes + $size > $this->budget) {
            throw new RuntimeException('Profile exceeded its disk budget.');
        }
        if ($this->bytes >= $this->nextCheck) {
            $free = disk_free_space($this->path);
            if ($free === false || $free < $this->budget - $this->bytes + 256 * self::MIB) {
                throw new RuntimeException('Insufficient free disk space for profile and 256 MiB reserve.');
            }
            $this->nextCheck = $this->bytes + 4 * self::MIB;
        }
        if (! isset($this->files[$stream])) {
            $file = fopen($this->path.'/'.$stream, 'xb');
            if ($file === false) {
                throw new RuntimeException("Cannot create {$stream}");
            }
            $this->files[$stream] = $file;
            $this->hashes[$stream] = hash_init('sha256');
            $this->stats[$stream] = ['rows' => 0, 'bytes' => 0];
        }
        if (fwrite($this->files[$stream], $line) !== $size) {
            throw new RuntimeException("Incomplete write to {$stream}");
        }
        hash_update($this->hashes[$stream], $line);
        $stats = $this->stats[$stream];
        $this->stats[$stream] = ['rows' => $stats['rows'] + 1, 'bytes' => $stats['bytes'] + $size];
        $this->bytes += $size;
    }

    /** @param array<string, mixed> $plan */
    public function finish(array $plan): int
    {
        $streams = [];
        foreach ($this->stats as $name => $stats) {
            if (! fflush($this->files[$name])) {
                throw new RuntimeException("Cannot flush {$name}");
            }
            $streams[$name] = $stats + ['sha256' => hash_final($this->hashes[$name])];
        }
        $this->append('manifest.json', $plan + ['streams' => $streams]);
        if (! fflush($this->files['manifest.json'])) {
            throw new RuntimeException('Incomplete manifest');
        }
        foreach ($this->files as $file) {
            fclose($file);
        }

        return $this->bytes;
    }

    public function abort(): void
    {
        foreach ($this->files as $name => $file) {
            if (is_resource($file)) {
                fclose($file);
            }
            unlink($this->path.'/'.$name);
        }
        rmdir($this->path);
    }
}

final readonly class PerformanceProfile
{
    public const array SIZES = [
        'small' => ['pages' => 100, 'media' => 500, 'editors' => 2, 'sites' => 1],
        'medium' => ['pages' => 10000, 'media' => 50000, 'editors' => 20, 'sites' => 5],
        'large' => ['pages' => 100000, 'media' => 500000, 'editors' => 100, 'sites' => 50],
        'enterprise' => ['pages' => 1000000, 'media' => 5000000, 'editors' => 500, 'sites' => 500],
    ];

    private const array LOCALES = ['ru', 'en'];

    private string $installation;

    private CollectReferences $collector;

    public function __construct(private ProfileOutput $output, private int $seed)
    {
        $this->installation = $this->id('installation', 0);
        $this->collector = new CollectReferences;
    }

    private function id(string $type, int $number): string
    {
        // Disjoint deterministic ID spaces for related records, including cross-site editor assignments.
        $kind = match ($type) {
            'installation' => 1, 'site' => 2, 'editor' => 3, 'page' => 4, 'media' => 5, 'section' => 6,
            default => throw new LogicException('Unknown identifier type'),
        };

        return sprintf('01950000-%04x-700%d-8000-%012x', $this->seed, $kind, $number);
    }

    /** @param array{pages: int, media: int, editors: int, sites: int} $size */
    public function generate(array $size): void
    {
        for ($i = 0; $i < $size['editors']; $i++) {
            $this->output->append('editors.jsonl', [
                'installation_id' => $this->installation, 'id' => $this->id('editor', $i),
                'name' => "Editor {$i}", 'email' => "editor-{$i}@example.test", 'is_active' => true,
            ]);
        }
        $pages = intdiv($size['pages'], $size['sites']);
        $media = intdiv($size['media'], $size['sites']);
        $staff = intdiv($size['editors'], $size['sites']);
        for ($site = 0; $site < $size['sites']; $site++) {
            $siteId = $this->id('site', $site);
            $authors = [];
            for ($n = 0; $n < max(2, $staff); $n++) {
                $author = $this->id('editor', ($site * $staff + $n) % $size['editors']);
                $authors[] = $author;
                $permissions = ['cms.document.read', 'cms.document.write', 'cms.document.preview'];
                if ($n === 0) {
                    $permissions[] = 'cms.publication.publish';
                }
                foreach ($permissions as $permission) {
                    $this->output->append('grants.jsonl', [
                        'panel' => 'admin', 'permission' => $permission, 'subject_type' => 'staff_user',
                        'subject_id' => $author, 'tenant_key' => 'global', 'context_key' => 'site:'.$siteId,
                    ]);
                }
            }
            if ($authors === []) {
                throw new LogicException('Expected an editor for each site.');
            }
            $this->site($site, $siteId, $authors, $pages, $media);
        }
    }

    /** @param non-empty-list<string> $authors */
    private function site(int $site, string $siteId, array $authors, int $pages, int $media): void
    {
        $domain = "site-{$site}.example.test";
        $context = new ExecutionContext(
            $this->installation, $this->installation, IsolationMode::Single,
            new ScopeDimension($this->installation, 'site', $siteId), 'ru', 'web', str_repeat('0', 64),
            ExecutionContext::defaultAppIdForInstallation($this->installation),
        );
        $this->output->append('sites.jsonl', [
            'context' => $context->toScalarProjection(), 'host' => $domain, 'locales' => self::LOCALES,
        ]);
        $firstFile = $site * $media;
        $this->media($siteId, $authors, $firstFile, $media);

        // Bound in-memory maps to a single site. Page bodies and revision history are streamed.
        $heads = [];
        $metadata = [];
        $sectionCount = intdiv($pages, 10);
        for ($i = 0; $i < $sectionCount; $i++) {
            $sectionId = $this->id('section', $site * $sectionCount + $i);
            foreach (self::LOCALES as $locale) {
                $body = new SectionBody(['heading' => ($locale === 'ru' ? 'Маршрут ' : 'Route ').$i]);
                $section = new DraftDocument(1, 1, NodeKind::Section,
                    new DocumentKey($context, $sectionId, $locale), 1, null, $body);
                $this->output->append('sections.jsonl', $section->toEnvelopeArray('w1'));
                $heads[$sectionId][$locale] = 1;
            }
        }
        $offset = $site * $pages;
        for ($i = 0; $i < $pages; $i++) {
            $page = $this->id('page', $offset + $i);
            $parent = $i === 0 ? null : $this->id('page', $offset + intdiv($i - 1, 5));
            $next = $this->id('page', $offset + ($i + 1) % $pages);
            $preset = $this->id('section', $site * $sectionCount + $i % $sectionCount);
            $slug = $i === 0 ? 'home' : "guide-{$i}";
            $this->output->append('pages.jsonl', [
                'installation_id' => $this->installation, 'site_id' => $siteId, 'document_id' => $page,
                'parent_id' => $parent, 'kind' => 'page', 'handle' => $slug,
            ]);
            $versions = 2 + crc32($page) % 3;
            foreach (self::LOCALES as $locale) {
                $title = ($locale === 'ru' ? 'Путеводитель ' : 'Travel guide ').$i;
                $key = new DocumentKey($context, $page, $locale);
                $heads[$page][$locale] = $versions;
                for ($v = 1; $v <= $versions; $v++) {
                    $seo = ['title' => "{$title} · {$v}", 'index' => $i % 20 !== 19];
                    $slots = $this->slots($locale, $i, $v, $title, $preset, $next, $firstFile, $sectionCount);
                    $doc = new DraftDocument(1, 1, NodeKind::Page, $key, $v, $v === 1 ? null : $v - 1,
                        new PageBody($parent, $slug, $seo, $slots));
                    $envelope = $doc->toEnvelopeArray('r'.$v);
                    $this->output->append('revisions.jsonl', [
                        'document' => $envelope, 'hash' => $doc->canonicalHash('r'.$v),
                        'authorId' => $authors[($i + $v) % count($authors)],
                        'createdAt' => gmdate(DATE_ATOM, 1735689600 + $i * 3600 + $v * 60),
                        'current' => $v === $versions,
                    ]);
                    if ($v === $versions) {
                        $metadata[$page][$locale] = ['slug' => $slug, 'parentId' => $parent, 'seo' => $seo];
                        $refs = $this->collector->collectDocumentArray($envelope, "{$page}/r{$v}");
                        $this->output->append('references.jsonl', [
                            'siteId' => $siteId, 'locale' => $locale, 'entries' => $refs->toArray(),
                        ]);
                    }
                }
            }
        }
        $map = (new CompileRoutes)->compileDocumentRoutes($context, $metadata,
            new RouteContributions(canonicalDomain: $domain, supportedLocales: self::LOCALES, releaseNo: 1));
        $release = Manifest::create($this->installation, $siteId, 'ru', 1, null, 'profile', 'agency',
            $heads, $map->entries, canonicalDomain: $domain, supportedLocales: self::LOCALES);
        $this->output->append('releases.jsonl', ['hash' => $release->manifestHash, 'manifest' => $release->toArray()]);
        $paths = [];
        foreach ($map->entries as $route) {
            $paths[$route->target][$route->locale] = $route->normalizedPath;
        }
        $this->traffic($siteId, $domain, $offset, $pages, $paths);
    }

    /** @param non-empty-list<string> $authors */
    private function media(string $siteId, array $authors, int $firstFile, int $media): void
    {
        for ($i = 0; $i < $media; $i++) {
            $index = $firstFile + $i;
            $id = $this->id('media', $index);
            $this->output->append('media.jsonl', new AssetRecord(
                id: $id, installationId: $this->installation, scopeType: 'site', scopeId: $siteId,
                folderId: null, shortId: sprintf('a%011x', $index), slug: "photo-{$index}", blobId: null,
                sha256: hash('sha256', $id), mimeType: 'image/jpeg', kind: 'image',
                sizeBytes: 32768 + crc32($id) % 4000000, width: 1600, height: 900, focalX: 0.5, focalY: 0.5,
                visibility: $i % 10 === 9 ? AssetVisibility::Protected : AssetVisibility::Public,
                status: AssetStatus::Active, altDefault: "View {$index}", title: "Photo {$index}",
                version: 1, uploadedBy: $authors[$i % count($authors)], deletedAt: null, revokedAt: null,
                tags: ['travel', 'city-'.($i % 16)],
            ));
        }
    }

    /** @return array<string, Slot> */
    private function slots(
        string $locale,
        int $page,
        int $revision,
        string $title,
        string $preset,
        string $next,
        int $firstFile,
        int $sectionCount,
    ): array {
        $mediaBlocks = [];
        for ($block = 0; $block < 2 + $page % 4; $block++) {
            // Shared hero across ten pages. Additional images stay in the page's public subset.
            $local = $block === 0 ? $page % $sectionCount : $page * 4 + $block - 1;
            $file = $this->id('media', $firstFile + $local + intdiv($local, 9));
            $mediaBlocks[] = new Placement("photo-{$block}", 'core.text-media', 1,
                preset: $block === 0 ? $preset : null,
                overrides: [
                    'text' => "{$title}, {$revision}. ".str_repeat($locale === 'ru' ? 'Достопримечательности и парки. ' : 'Sights and parks. ', 1 + $block),
                    'image' => (new ImageUse($file, $title, false))->toArray(),
                ] + ($block === 0 ? [] : ['heading' => "{$title} / {$block}"]));
        }

        return ['main' => new Slot('main', [
            new Placement('title', 'core.heading', 1, overrides: ['heading' => $title, 'level' => 'h1']),
            new Placement('gallery', 'core.group', 1, overrides: ['label' => $title],
                slots: ['main' => new Slot('main', $mediaBlocks)]),
            new Placement('next', 'core.link', 1, overrides: [
                'link' => (new InternalLink($locale === 'ru' ? 'Далее' : 'Next', $next))->toArray(),
            ]),
        ])];
    }

    /** @param array<string, array<string, string>> $paths */
    private function traffic(string $siteId, string $domain, int $offset, int $pages, array $paths): void
    {
        $hotPages = intdiv($pages, 5);
        for ($request = 0; $request < 10 * $pages; $request++) {
            $hot = $request % 5 !== 4;
            $pick = crc32("{$siteId}/{$request}");
            $position = $hot ? $pick % $hotPages : $hotPages + $pick % ($pages - $hotPages);
            $target = $this->id('page', $offset + $position);
            $locale = $request % 4 === 3 ? 'en' : 'ru';
            $this->output->append('traffic.jsonl', [
                'method' => 'GET', 'host' => $domain, 'path' => $paths[$target][$locale],
                'target' => $target, 'locale' => $locale, 'hot' => $hot,
            ]);
        }
    }
}

/** @param list<string> $arguments */
function generatePerformanceProfile(array $arguments): void
{
    $options = [];
    foreach ($arguments as $argument) {
        if (preg_match('/^--(profile|name|seed|max-mib)=(.+)$/D', $argument, $parts) === 1) {
            $key = $parts[1];
            $value = $parts[2];
        } elseif ($argument === '--write') {
            $key = 'write';
            $value = 'yes';
        } else {
            throw new InvalidArgumentException('Use --profile=small|medium|large|enterprise [--seed=N] [--max-mib=N] [--name=slug] [--write]');
        }
        if (isset($options[$key])) {
            throw new InvalidArgumentException("Duplicate option {$key}");
        }
        $options[$key] = $value;
    }
    $profile = strtolower($options['profile'] ?? 'small');
    $size = PerformanceProfile::SIZES[$profile] ?? throw new InvalidArgumentException('Unknown profile.');
    $name = $options['name'] ?? $profile;
    $seed = $options['seed'] ?? '42';
    $max = $options['max-mib'] ?? '16';
    if (preg_match('/^[a-z][a-z0-9-]{0,47}$/D', $name) !== 1
        || ! ctype_digit($seed) || (int) $seed > 65535
        || ! ctype_digit($max) || (int) $max < 1 || (int) $max > 65536) {
        throw new InvalidArgumentException('Expected a safe name, seed 0..65535 and max-mib 1..65536.');
    }

    $required = (int) ceil($size['pages'] * 48 / 1024) + 1;
    $plan = ['format' => 'flexcms.performance.v1', 'profile' => $profile, 'seed' => (int) $seed,
        'counts' => $size, 'requiredMiB' => $required];
    if (! isset($options['write'])) {
        echo json_encode($plan + ['written' => false], JSON_THROW_ON_ERROR)."\n";

        return;
    }
    if ((int) $max < $required) {
        throw new RuntimeException("Insufficient budget. Requires --max-mib={$required} or higher.");
    }
    $directory = dirname(__DIR__, 2);
    foreach (['build', 'performance', 'profiles'] as $segment) {
        $directory .= '/'.$segment;
        if (is_link($directory) || (! is_dir($directory) && ! mkdir($directory, 0700))) {
            throw new RuntimeException("Unsafe output parent {$directory}");
        }
    }
    $output = new ProfileOutput($directory.'/'.$name, $required * 1048576);
    try {
        (new PerformanceProfile($output, (int) $seed))->generate($size);
        $bytes = $output->finish($plan);
    } catch (Throwable $exception) {
        $output->abort();
        throw $exception;
    }
    echo json_encode($plan + ['written' => true, 'bytes' => $bytes, 'peakBytes' => memory_get_peak_usage(true),
        'output' => 'build/performance/profiles/'.$name], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
}

try {
    generatePerformanceProfile(array_slice($argv ?? [], 1));
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage()."\n");
    exit(1);
}
