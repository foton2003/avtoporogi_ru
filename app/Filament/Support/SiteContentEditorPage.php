<?php

namespace App\Filament\Support;

use App\Enums\AdminPermission;
use App\Filament\Pages\SitePagesPage;
use App\Models\User;
use App\Services\SiteContent\SitePageContentAdminService;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

abstract class SiteContentEditorPage extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.site-content.editor';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** @return list<AdminPermission> */
    abstract protected static function viewPermissions(): array;

    /** @return list<AdminPermission> */
    abstract protected static function updatePermissions(): array;

    /** @return array<string, mixed> */
    abstract protected function loadState(SitePageContentAdminService $service): array;

    /** @param array<string, mixed> $data */
    abstract protected function persistState(SitePageContentAdminService $service, User $actor, array $data): void;

    abstract protected function successNotificationTitle(): string;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User
            && collect(static::viewPermissions())
                ->every(fn (AdminPermission $permission): bool => $user->canPerformAdminAction($permission));
    }

    public function canUpdate(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User
            && collect(static::updatePermissions())
                ->every(fn (AdminPermission $permission): bool => $user->canPerformAdminAction($permission));
    }

    public function mount(SitePageContentAdminService $service): void
    {
        abort_unless(static::canAccess(), 403);

        $this->form->fill($this->loadState($service));
    }

    public function save(SitePageContentAdminService $service): void
    {
        $actor = Filament::auth()->user();

        if (! $actor instanceof User || ! $this->canUpdate()) {
            throw new AuthorizationException('Недостаточно прав для сохранения содержимого страницы.');
        }

        try {
            $this->persistState($service, $actor, $this->form->getState());
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [
                    str_starts_with($field, 'data.') ? $field : 'data.'.$field => $messages,
                ])
                ->all());
        }

        $this->form->fill($this->loadState($service));

        Notification::make()
            ->success()
            ->title($this->successNotificationTitle())
            ->send();
    }

    public function getSubheading(): ?string
    {
        return $this->canUpdate()
            ? 'Изменения вступят в силу после сохранения страницы.'
            : 'Режим просмотра: изменения и сохранение недоступны для вашей роли.';
    }

    protected function sectionLayout(
        string $statePath = 'section_layout',
        string $identifier = 'id',
        bool $withVisibility = true,
        bool $reorderable = true,
        ?string $description = null,
    ): Section {
        $fields = [Hidden::make($identifier), Hidden::make('_label')->dehydrated(false)];

        if ($withVisibility) {
            $fields[] = Toggle::make('is_active')->label('Показывать блок');
        }

        return Section::make('Порядок и видимость блоков')
            ->description($description)
            ->collapsible()
            ->collapsed()
            ->schema([
                Repeater::make($statePath)
                    ->hiddenLabel()
                    ->schema($fields)
                    ->defaultItems(0)
                    ->addable(false)
                    ->deletable(false)
                    ->reorderable(fn (): bool => $reorderable && $this->canUpdate())
                    ->reorderableWithButtons(fn (): bool => $reorderable && $this->canUpdate())
                    ->itemLabel(fn (Schema $schema): ?string => $schema->getRawState()['_label'] ?? null),
            ]);
    }

    /** @return array<string, string> */
    public function getBreadcrumbs(): array
    {
        return [
            SitePagesPage::getUrl() => 'Страницы сайта',
            $this->getTitle(),
        ];
    }
}
