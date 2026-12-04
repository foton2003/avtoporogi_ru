<?php

namespace App\Filament\Pages\SiteContent;

use App\Enums\AdminPermission;
use App\Enums\DeliveryPriceMode;
use App\Filament\Support\SiteContentEditorPage;
use App\Models\User;
use App\Services\SiteContent\SitePageContentAdminService;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class EditPaymentPage extends SiteContentEditorPage
{
    protected static ?string $slug = 'content/site-pages/payment';

    public function getTitle(): string
    {
        return 'Оплата и доставка';
    }

    protected static function viewPermissions(): array
    {
        return [AdminPermission::ViewPaymentMethods, AdminPermission::ViewDeliveryMethods];
    }

    protected static function updatePermissions(): array
    {
        return [AdminPermission::ManagePaymentMethods, AdminPermission::ManageDeliveryMethods];
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->disabled(fn (): bool => ! $this->canUpdate())
            ->components([
                $this->sectionLayout(
                    identifier: 'code',
                    description: 'Эти настройки действуют на карточки страницы. Доступность и порядок способов оформления заказа задаются ниже.',
                ),
                Section::make('Способы оплаты')
                    ->collapsible()
                    ->collapsed()
                    ->schema([
                        Repeater::make('payment_methods')
                            ->label('Оплата')
                            ->schema([
                                Hidden::make('id'),
                                Hidden::make('_label')->dehydrated(false),
                                TextInput::make('title')
                                    ->label('Название в оформлении заказа')
                                    ->required()
                                    ->maxLength(255),
                                Toggle::make('is_active')->label('Доступен при оформлении заказа'),
                                Textarea::make('description')
                                    ->label('Краткое описание в оформлении заказа')
                                    ->rows(3)
                                    ->maxLength(5000)
                                    ->columnSpanFull(),
                                TextInput::make('page_title')
                                    ->label('Заголовок на странице «Оплата и доставка»')
                                    ->maxLength(255)
                                    ->columnSpanFull(),
                                Textarea::make('page_description')
                                    ->label('Полное описание на странице «Оплата и доставка»')
                                    ->rows(5)
                                    ->maxLength(5000)
                                    ->columnSpanFull(),
                            ])
                            ->columns(2)
                            ->addable(false)
                            ->deletable(false)
                            ->reorderable()
                            ->collapsible()
                            ->itemLabel(fn (array $state): string => (string) ($state['title'] ?? $state['_label'] ?? 'Способ оплаты'))
                            ->columnSpanFull(),
                    ]),
                Section::make('Способы доставки')
                    ->collapsible()
                    ->collapsed()
                    ->schema([
                        Repeater::make('delivery_methods')
                            ->label('Доставка')
                            ->schema([
                                Hidden::make('id'),
                                Hidden::make('_label')->dehydrated(false),
                                TextInput::make('title')
                                    ->label('Название в оформлении заказа')
                                    ->required()
                                    ->maxLength(255),
                                TextInput::make('base_price')
                                    ->label('Базовая стоимость')
                                    ->numeric()
                                    ->minValue(0)
                                    ->step(0.01)
                                    ->prefix('₽')
                                    ->required(),
                                Select::make('price_mode')
                                    ->label('Режим стоимости')
                                    ->options(DeliveryPriceMode::options())
                                    ->required(),
                                Toggle::make('is_active')->label('Доступен при оформлении заказа'),
                                Textarea::make('description')
                                    ->label('Краткое описание в оформлении заказа')
                                    ->rows(3)
                                    ->maxLength(5000)
                                    ->columnSpanFull(),
                                TextInput::make('page_title')
                                    ->label('Заголовок на странице «Оплата и доставка»')
                                    ->maxLength(255)
                                    ->columnSpanFull(),
                                Textarea::make('page_description')
                                    ->label('Полное описание на странице «Оплата и доставка»')
                                    ->rows(5)
                                    ->maxLength(5000)
                                    ->columnSpanFull(),
                            ])
                            ->columns(2)
                            ->addable(false)
                            ->deletable(false)
                            ->reorderable()
                            ->collapsible()
                            ->itemLabel(fn (array $state): string => (string) ($state['title'] ?? $state['_label'] ?? 'Способ доставки'))
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    protected function loadState(SitePageContentAdminService $service): array
    {
        return $service->paymentState();
    }

    protected function persistState(SitePageContentAdminService $service, User $actor, array $data): void
    {
        $service->savePayment($actor, $data);
    }

    protected function successNotificationTitle(): string
    {
        return 'Способы оплаты и доставки сохранены';
    }
}
