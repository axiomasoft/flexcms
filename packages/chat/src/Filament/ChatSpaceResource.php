<?php

declare(strict_types=1);

namespace Flex\Chat\Filament;

use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Chatom\Actors\Data\ActorRef;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Flex\Access\Contracts\AccessChecker;
use Flex\Chat\ChatManager;
use Flex\Chat\ChatModule;
use Flex\Chat\Filament\Resources\ChatSpaces\ListChatSpaces;
use Flex\Chat\Models\ChatSiteSpace;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Panels\Concerns\GatesNavigationByFeature;
use Flex\Panels\Concerns\ScopesToActiveScope;
use Flex\Panels\Registries\NavigationRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;

/**
 * Audit fix #2: replaces legacy ChatSpacesPage with ChatSpaceResource using AuthorizesResource.
 * All actions go exclusively through ChatManager and enforce `chat.write` separately from `chat.read`.
 */
final class ChatSpaceResource extends Resource
{
    use AuthorizesResource, GatesNavigationByFeature, ScopesToActiveScope {
        ScopesToActiveScope::modifyEloquentQuery insteadof AuthorizesResource;
    }

    #[\Override]
    protected static ?string $model = ChatSiteSpace::class;

    #[\Override]
    protected static ?string $slug = 'chat-spaces';

    protected static ?string $azguardKey = 'chat-spaces';

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    #[\Override]
    protected static ?int $navigationSort = 10;

    public static function getNavigationGroup(): string
    {
        return NavigationRegistry::GROUP_COMMUNICATIONS;
    }

    public static function getNavigationLabel(): string
    {
        return self::trans('admin.communications.chat');
    }

    public static function getModelLabel(): string
    {
        return self::trans('admin.communications.chat');
    }

    public static function canWrite(): bool
    {
        $user = Auth::guard()->user();
        if (! $user instanceof Principal || ! app()->bound(AccessChecker::class)) {
            return false;
        }

        return app(AccessChecker::class)->allowed($user, ChatModule::SPACE_ENTITY, 'chat.write');
    }

    public static function assertCanWrite(): Principal
    {
        $user = Auth::guard()->user();
        if (! $user instanceof Principal || ! app()->bound(AccessChecker::class)) {
            throw new AuthorizationException('forbidden', 403);
        }
        if (! app(AccessChecker::class)->allowed($user, ChatModule::SPACE_ENTITY, 'chat.write')) {
            throw new AuthorizationException('forbidden', 403);
        }

        return $user;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('space_key')
                    ->label('Space')
                    ->searchable()
                    ->badge(),
                TextColumn::make('chatom_space_id')
                    ->label('Chatom Space ID')
                    ->copyable(),
                TextColumn::make('subject_type')
                    ->label('Subject Type')
                    ->searchable(),
                TextColumn::make('subject_id')
                    ->label('Subject ID')
                    ->searchable(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge(),
            ])
            ->headerActions([
                Action::make('open_thread')
                    ->label('New Thread')
                    ->icon(Heroicon::OutlinedPlus)
                    ->visible(static fn (): bool => self::canWrite())
                    ->schema([
                        TextInput::make('subject_type')->required()->default('support')->maxLength(64),
                        TextInput::make('subject_id')->required()->maxLength(128),
                        TextInput::make('title')->required()->maxLength(200),
                    ])
                    ->action(function (array $data): void {
                        $principal = self::assertCanWrite();
                        $actor = ActorRef::of(ChatManager::DEFAULT_ACTOR_TYPE, $principal->principalId());
                        app(ChatManager::class)->openThread(
                            context: app(ExecutionContext::class),
                            principal: $principal,
                            subjectType: self::str($data['subject_type'] ?? 'support'),
                            subjectId: self::str($data['subject_id'] ?? ''),
                            title: self::str($data['title'] ?? ''),
                            createdBy: $actor,
                        );
                        Notification::make()->success()->title('Thread opened')->send();
                    }),
            ])
            ->recordActions([
                Action::make('reply')
                    ->label('Reply')
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->visible(static fn (): bool => self::canWrite())
                    ->schema([
                        TextInput::make('channel_id')->required()->maxLength(128),
                        Textarea::make('body')->required()->rows(3),
                    ])
                    ->action(function (array $data): void {
                        $principal = self::assertCanWrite();
                        $actor = ActorRef::of(ChatManager::DEFAULT_ACTOR_TYPE, $principal->principalId());
                        app(ChatManager::class)->sendMessage(
                            context: app(ExecutionContext::class),
                            principal: $principal,
                            channelId: self::str($data['channel_id'] ?? ''),
                            sender: $actor,
                            body: self::str($data['body'] ?? ''),
                        );
                        Notification::make()->success()->title('Message sent')->send();
                    }),
            ])
            ->emptyStateHeading(self::trans('admin.communications.chat'));
    }

    /** @return array<string, PageRegistration> */
    public static function getPages(): array
    {
        return [
            'index' => ListChatSpaces::route('/'),
        ];
    }

    private static function trans(string $key): string
    {
        $value = __($key);

        return is_string($value) ? $value : $key;
    }

    private static function str(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
