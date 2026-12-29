<?php

declare(strict_types=1);

namespace App\Publication;

use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\MenuBody;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\PageWorkspace;
use FlexCMS\Publication\Contracts\ReleaseRepository;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\Data\ReleaseCandidate;
use FlexCMS\Publication\Data\ReleaseRef;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Http\PublicationRoutes;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Publication\PrepareRelease;
use FlexCMS\Publication\PublishRelease;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Context\SiteExecution;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Response;

final class PublicationPanel
{
    public static function hostAllowed(string $domain): bool
    {
        $allowed = config('flexcms.publication.allowed_hosts', ['*']);
        if (! is_array($allowed) || $allowed === []) {
            return false;
        }
        $normalized = strtolower(trim($domain));
        foreach ($allowed as $pattern) {
            if (! is_string($pattern) || $pattern === '') {
                continue;
            }
            $pattern = strtolower(trim($pattern));
            if ($pattern === '*' || $pattern === $normalized) {
                return true;
            }
            if (str_starts_with($pattern, '*.') && str_ends_with($normalized, substr($pattern, 1))) {
                return true;
            }
        }

        return false;
    }

    public static function localDomain(string $domain): bool
    {
        return self::hostAllowed($domain);
    }

    public function __invoke(Request $request): Response
    {
        try {
            $input = SiteInput::http($request);
            if ($input->domain === null || ! self::hostAllowed($input->domain)) {
                throw new Denied('domain', 404);
            }
            $site = app(ResolveSite::class)->handle($input);
            if (! SiteUser::fromGuard() instanceof SiteUser) {
                throw new Denied('authentication_required', 401);
            }
            $viewer = Viewer::authenticated($site);

            return app(SiteExecution::class)->run($site, $viewer, function () use ($request, $site, $viewer): Response {
                $access = app(PublicationAuthorizer::class);
                foreach (['panel', 'read', 'preview'] as $right) {
                    $access->assertAllowed($site, $viewer, $right);
                }
                $principal = $access->assertAllowed($site, $viewer, 'publish');
                if (! $request->hasSession() || $request->session()->getId() === '') {
                    throw new Denied('session');
                }
                $session = $request->session()->getId();
                $binding = hash('sha256', json_encode([
                    'publication.confirm', $site->installationId, $site->siteId, $principal->principalId(), $session,
                ], JSON_THROW_ON_ERROR));
                $rows = app(ReleaseRepository::class);
                if (! $request->isMethod('POST')) {
                    return $this->index($site, $viewer, $rows);
                }
                $data = $request->post();
                unset($data['_token']);
                if (array_keys($data) === ['confirm'] && is_string($data['confirm'])) {
                    // Only the authenticated command travels with the form. Publish owns candidate TTL and replay.
                    try {
                        $sealed = json_decode(Crypt::decryptString($data['confirm']), true, flags: JSON_THROW_ON_ERROR);
                    } catch (DecryptException|\JsonException $e) {
                        throw new PublicationException('invalid_confirmation', 409, previous: $e);
                    }
                    if (($sealed['binding'] ?? null) !== $binding || ! is_array($sealed['command'] ?? null)) {
                        throw new PublicationException('invalid_confirmation', 409);
                    }
                    $command = new PublishInput(...$sealed['command']);
                    $receipt = app(PublishRelease::class)->handle($site, $viewer, $command);

                    return $this->screen(['receipt' => $receipt]);
                }

                $base = $rows->load($site, $rows->head($site));
                if (($data['base'] ?? null) !== 'g'.($base->generation ?? 0)) {
                    throw new PublicationException('stale_base_generation', 409);
                }
                $adapter = app(PanelChanges::class);
                if (isset($data['restore']) && count($data) === 2 && $base !== null && is_string($data['restore'])
                    && preg_match('/^[1-9][0-9]*$/D', $data['restore']) === 1) {
                    $source = $this->generation($site, $rows, (int) $data['restore']);
                    $changes = $adapter->restore($base, $source);
                } elseif (array_diff(array_keys($data), ['base', 'theme', 'drafts', 'withdraw']) === []
                    && is_string($data['theme'] ?? null) && is_array($data['drafts'] ?? []) && is_array($data['withdraw'] ?? [])) {
                    $draftChoices = [];
                    foreach ($data['drafts'] ?? [] as $item) {
                        if (! is_string($item)) {
                            throw new PublicationException('invalid_selection');
                        }
                        $draftChoices[] = $item;
                    }
                    $withdrawChoices = [];
                    foreach ($data['withdraw'] ?? [] as $item) {
                        if (! is_string($item)) {
                            throw new PublicationException('invalid_selection');
                        }
                        $withdrawChoices[] = $item;
                    }
                    $changes = $adapter->drafts($site, $viewer, $base, $data['theme'], $draftChoices, $withdrawChoices);
                } else {
                    throw new PublicationException('invalid_selection');
                }
                $candidate = app(PrepareRelease::class)->handle($site, $viewer, $changes, $session);
                $review = $this->review($site, $candidate, $base);
                $token = Crypt::encryptString(json_encode([
                    'binding' => $binding,
                    'command' => PublishInput::fromCandidate($candidate, bin2hex(random_bytes(24))),
                ], JSON_THROW_ON_ERROR));

                return $this->screen(['candidate' => $candidate, 'review' => $review, 'token' => $token] + ['restore' => $data['restore'] ?? null]);
            });
        } catch (PublicationException|ContentException $e) {
            return $this->screen(['error' => $e->errorCode], $e->httpStatus);
        } catch (Denied $e) {
            $code = $e->getCode();

            return $this->screen(['error' => 'denied'], $code !== 0 ? $code : 403);
        }
    }

    private function generation(SiteScope $site, ReleaseRepository $rows, int $number): Manifest
    {
        $manifest = $rows->load($site, new ReleaseRef($site->installationId, $site->siteId, $number));
        if (! $manifest instanceof Manifest) {
            throw new PublicationException('release_not_found', 404);
        }

        return $manifest;
    }

    private function index(SiteScope $site, Viewer $viewer, ReleaseRepository $rows): Response
    {
        $base = $rows->load($site, $rows->head($site));
        $history = [];
        $previous = null;
        foreach ($rows->listReleases($site) as $item) {
            if ($item['release_no'] > ($base->releaseNo ?? 0)) {
                break;
            }
            $current = $this->generation($site, $rows, $item['release_no']);
            $history[] = $item + ['generation' => $item['release_no'], 'changes' => $this->diff($previous, $current), 'theme' => $current->theme];
            $previous = $current;
        }
        $documents = app(DocumentRepository::class);
        $locales = PanelChanges::locales($site, $base);
        $drafts = $paths = [];
        if ($base instanceof Manifest) {
            foreach ($base->routes as $route) {
                if ($route->owner === 'cms.content' && $route->kind === 'canonical') {
                    $paths[] = [$route->target, $route->locale, $base->nodes[$route->target][$route->locale], $route->normalizedPath];
                }
            }
        }
        foreach (app(PageWorkspace::class)->index($site, $viewer, published: $base->nodes ?? []) as $page) {
            if (($page['draftVersion'] ?? null) !== null && in_array($page['locale'] ?? null, $locales, true)) {
                $drafts[] = [$page['nodeId'], $page['locale'], $page['draftVersion'], $page['title'], $page['path']];
            }
        }
        foreach (['main-menu', ...$documents->sectionIds($site)] as $id) {
            foreach ($locales as $locale) {
                $draft = $documents->readDraft($site, new DocumentKey($site, $id, $locale));
                if ($draft !== null) {
                    $drafts[] = [$id, $locale, $draft->version, $draft->body instanceof MenuBody ? 'Меню сайта' : 'Секция '.$id, null];
                }
            }
        }
        $themes = array_keys(app(BlockRegistry::class)->themes);

        return $this->screen(['base' => $base, 'themes' => $themes, 'drafts' => $drafts, 'paths' => $paths, 'history' => $history]);
    }

    /** @return list<string> */
    private function diff(?Manifest $before, Manifest $after): array
    {
        $old = $before->nodes ?? [];
        $changes = [];
        $paths = [];
        foreach ([$before, $after] as $version => $manifest) {
            foreach ($manifest->routes ?? [] as $route) {
                if ($route->kind === 'canonical' && $route->owner === 'cms.content') {
                    $paths[$route->target][$route->locale][$version] = $route->normalizedPath;
                }
            }
        }
        foreach ($old + $after->nodes as $id => $_) {
            foreach (($old[$id] ?? []) + ($after->nodes[$id] ?? []) as $locale => $_revision) {
                $from = $old[$id][$locale] ?? null;
                $to = $after->nodes[$id][$locale] ?? null;
                $oldPath = $paths[$id][$locale][0] ?? null;
                $newPath = $paths[$id][$locale][1] ?? null;
                if ($from !== $to || $oldPath !== $newPath) {
                    $label = $oldPath ?? $newPath ?? $id;
                    if ($oldPath !== null && $newPath !== null && $oldPath !== $newPath) {
                        $label .= ' → '.$newPath;
                    }
                    $changes[] = "$label ($locale) ".($from ?? '—').' → '.($to ?? 'снято');
                }
            }
        }
        if (($before->theme ?? null) !== $after->theme) {
            $changes[] = 'Тема '.($before->theme ?? '—').' → '.$after->theme;
        }

        return $changes;
    }

    /** @return array{pages: list<array{0: mixed, 1: string, 2: bool}>, links: list<array{0: string, 1: string}>, changes: list<string>} */
    private function review(SiteScope $site, ReleaseCandidate $candidate, ?Manifest $base): array
    {
        $manifest = $candidate->manifest;
        $paths = $pages = $links = $affected = [];
        foreach ($candidate->impact->affectedPages as $page) {
            $affected[$page['nodeId']][$page['locale']] = true;
        }
        foreach ($manifest->routes as $route) {
            if ($route->owner === 'cms.content' && $route->kind === 'canonical') {
                $paths[$route->locale][$route->target] = $route->normalizedPath;
            }
        }
        foreach ($manifest->nodes as $id => $locales) {
            foreach ($locales as $locale => $revision) {
                $key = new RevisionKey(new DocumentKey($site, $id, $locale), $revision);
                $body = app(DocumentRepository::class)->read($site, $key)->body;
                if ($body instanceof PageBody) {
                    $pages[] = [$body->seo['title'] ?? $body->slug, $paths[$locale][$id], isset($affected[$id][$locale])];
                } elseif ($body instanceof MenuBody) {
                    foreach ($body->items as $item) {
                        $target = $item->href ?? ($item->targetNodeId !== null ? $paths[$locale][$item->targetNodeId] : '');
                        $links[] = [$item->label, $target];
                    }
                }
            }
        }

        return ['pages' => $pages, 'links' => $links, 'changes' => $this->diff($base, $manifest)];
    }

    /** @param array<string, mixed> $data */
    private function screen(array $data, int $status = 200): Response
    {
        return response()->view('release-panel::publication', $data + ['status' => $status], $status, PublicationRoutes::SECURITY_HEADERS);
    }
}
