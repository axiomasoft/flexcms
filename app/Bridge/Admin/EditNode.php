<?php

declare(strict_types=1);

namespace App\Bridge\Admin;

use FlexCMS\Sites\ActionRequest;
use FlexCMS\Sites\Authorize;
use FlexCMS\Sites\NodeOperation;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\Viewer;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

final class EditNode extends Component
{
    #[Locked]
    public string $id = '';

    #[Locked]
    public int $version = 0;

    public function mount(string $id): void
    {
        $this->id = $id;
        $version = $this->preview()['version'] ?? 0;
        $this->version = is_int($version) ? $version : 0;
    }

    /** @return array<string, mixed> */
    private function preview(): array
    {
        $site = app(ResolveSite::class)->handle(SiteInput::http(request()));
        /** @var array<string, mixed> $preview */
        $preview = app(RequireSite::class)->run($site, fn (): array => app(NodeOperation::class)->preview($site, Viewer::authenticated($site), $this->id));

        return $preview;
    }

    public function save(string $title): void
    {
        $site = app(ResolveSite::class)->handle(SiteInput::http(request()));
        $this->version = app(RequireSite::class)->run($site, fn (): int => app(NodeOperation::class)->edit($site, Viewer::authenticated($site), $this->id, $this->version, ['title' => $title]));
    }

    public function render(): View
    {
        $site = app(ResolveSite::class)->handle(SiteInput::http(request()));
        $preview = $this->preview();
        $edit = app(RequireSite::class)->run($site, fn () => app(Authorize::class)->handle(
            $site, Viewer::authenticated($site), new ActionRequest('pages', 'edit', ['title'], $this->id)));

        /** @var view-string $viewName */
        $viewName = 'sites::editor';

        return view($viewName, ['title' => $preview['title'] ?? '', 'editable' => $edit->allowed]);
    }
}
