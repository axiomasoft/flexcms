<?php

declare(strict_types=1);

namespace FlexCMS\Chat\Filament;

use BackedEnum;
use Chatom\Actors\Data\ActorRef;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use FlexCMS\Chat\SiteChatChannelService;
use FlexCMS\Chat\SiteChatContext;
use FlexCMS\Sites\Admin\Contracts\RequiresSiteRight;
use FlexCMS\Sites\SiteScope;
use Packman\Filament\Concerns\Authorization\AuthorizesPage;

final class ChatSpacesPage extends Page implements HasTable, RequiresSiteRight
{
    use AuthorizesPage;
    use InteractsWithTable;

    protected static ?string $slug = 'chat-spaces';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static ?int $navigationSort = 20;

    protected string $view = 'chat-admin::filament.chat-spaces-page';

    public static function siteRight(): string
    {
        return 'chat.read';
    }

    public static function getNavigationGroup(): string
    {
        return self::trans('admin.nav.communication');
    }

    public static function getNavigationLabel(): string
    {
        return self::trans('admin.chat.navigation');
    }

    public function getTitle(): string
    {
        return self::trans('admin.chat.plural_label');
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('open_thread')
                ->label(self::trans('admin.chat.actions.open_thread'))
                ->icon(Heroicon::OutlinedPlus)
                ->modalHeading(self::trans('admin.chat.actions.open_thread'))
                ->schema([
                    TextInput::make('subject_type')
                        ->label(self::trans('admin.chat.fields.subject_type'))
                        ->default('support_ticket')
                        ->required()
                        ->maxLength(64),
                    TextInput::make('subject_id')
                        ->label(self::trans('admin.chat.fields.subject_id'))
                        ->required()
                        ->maxLength(128),
                    TextInput::make('title')
                        ->label(self::trans('admin.chat.fields.title'))
                        ->required()
                        ->maxLength(200),
                ])
                ->action(function (array $data): void {
                    $ctx = SiteChatContext::fromSiteScope(app(SiteScope::class));
                    $subjectType = $data['subject_type'] ?? 'support_ticket';
                    $subjectId = $data['subject_id'] ?? '';
                    $title = $data['title'] ?? '';
                    app(SiteChatChannelService::class)->openSupportThread(
                        ctx: $ctx,
                        subjectType: is_string($subjectType) ? $subjectType : 'support_ticket',
                        subjectId: is_string($subjectId) ? $subjectId : '',
                        title: is_string($title) ? $title : '',
                    );

                    Notification::make()
                        ->success()
                        ->title(self::trans('admin.chat.messages.thread_opened'))
                        ->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->loadRecords())
            ->columns([
                TextColumn::make('title')
                    ->label(self::trans('admin.chat.fields.title'))
                    ->searchable()
                    ->weight('medium'),
                TextColumn::make('space_key')
                    ->label(self::trans('admin.chat.columns.space_key'))
                    ->copyable(),
                TextColumn::make('subject_type')
                    ->label(self::trans('admin.chat.columns.subject_type'))
                    ->badge(),
                TextColumn::make('subject_id')
                    ->label(self::trans('admin.chat.columns.subject_id'))
                    ->searchable(),
                TextColumn::make('locale')
                    ->label(self::trans('admin.chat.columns.locale'))
                    ->badge(),
            ])
            ->emptyStateHeading(self::trans('admin.chat.plural_label'));
    }

    /** @return array<string, array<string, mixed>> */
    private function loadRecords(): array
    {
        $ctx = SiteChatContext::fromSiteScope(app(SiteScope::class));
        $viewer = ActorRef::of(
            SiteChatChannelService::DEFAULT_ACTOR_TYPE,
            SiteChatChannelService::DEFAULT_ACTOR_ID,
        );
        $page = app(SiteChatChannelService::class)->listSiteThreads($ctx, $viewer);
        $rows = [];

        foreach ($page->items as $channel) {
            $id = $channel->id->value;
            $extra = $channel->extraData;
            $rows[$id] = [
                'title' => $channel->title ?? $channel->name ?? $id,
                'space_key' => $ctx->spaceKey(),
                'subject_type' => (string) ($extra['subject_type'] ?? 'support'),
                'subject_id' => (string) ($extra['subject_id'] ?? $id),
                'locale' => (string) ($extra['locale'] ?? $ctx->locale),
            ];
        }

        return $rows;
    }

    private static function trans(string $key): string
    {
        $value = __($key);

        return is_string($value) ? $value : $key;
    }
}
