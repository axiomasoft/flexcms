<?php

declare(strict_types=1);

namespace App\Bridge\Admin;

use FlexCMS\Sites\ActionRequest;
use FlexCMS\Sites\Authorize;
use FlexCMS\Sites\NodeOperation;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\Viewer;
use Livewire\Attributes\Locked;
use Livewire\Component;

final class EditNode extends Component
{
    #[Locked]
    public string $id;

    #[Locked]
    public int $version;

    public function mount(string $id): void
    {
        $this->id = $id;
        $this->version = $this->preview()['version'];
    }

    private function preview(): array
    {
        $site = app(ResolveSite::class)->handle(SiteInput::http(request()));

        return app(RequireSite::class)->run($site, fn () => app(NodeOperation::class)->preview($site, Viewer::authenticated($site), $this->id));
    }

    public function save(string $title): void
    {
        $site = app(ResolveSite::class)->handle(SiteInput::http(request()));
        $this->version = app(RequireSite::class)->run($site, fn () => app(NodeOperation::class)->edit($site, Viewer::authenticated($site), $this->id, $this->version, ['title' => $title]));
    }

    public function render()
    {
        $site = app(ResolveSite::class)->handle(SiteInput::http(request()));
        $preview = $this->preview();
        $edit = app(RequireSite::class)->run($site, fn () => app(Authorize::class)->handle(
            $site, Viewer::authenticated($site), new ActionRequest('pages', 'edit', ['title'], $this->id)));

        return view('sites::editor', ['title' => $preview['title'], 'editable' => $edit->allowed]);
    }
}
