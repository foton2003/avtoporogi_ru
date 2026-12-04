@if ($configurationReview)
    <x-filament::section heading="Подтверждение изменений CSV">
        <div class="space-y-4">
            <p>Импорт #{{ $configurationReview['run_id'] }} · {{ $configurationReview['preview_stage'] }} · {{ $configurationReview['preview_progress'] }}%</p>
            <progress max="100" value="{{ $configurationReview['preview_progress'] }}" class="w-full"></progress>
            <p>Подготовка выполняется в фоне. Страницу можно закрыть и открыть снова. До подтверждения каталог не изменяется.</p>
            @if ($configurationReview['preview_error'])
                <p role="alert">{{ $configurationReview['preview_error'] }}</p>
            @endif
            @if ($configurationReview['preview_state'] === 'failed')
                <x-filament::button color="gray" wire:click="retryPreview">Повторить подготовку</x-filament::button>
            @endif
            @if ($configurationReview['preview_state'] === 'ready')
                @if (in_array($configurationReview['mode'] ?? null, ['full', 'partial'], true))
                    <p>Полное соответствие Excel: {{ $configurationReview['excel_complete'] ? 'подтверждено' : 'не подтверждено — есть сохранённые исключения' }}.</p>
                    @if ($configurationReview['mode'] === 'partial') <p>Режим PARTIAL: отсутствие позиции не приводит к архивированию.</p> @endif
                    <p>Создать: {{ $configurationReview['assortment_counts']['new'] }};
                        обновить: {{ $configurationReview['assortment_counts']['updates'] }};
                        архивировать: {{ $configurationReview['assortment_counts']['archive'] }};
                        сохранить без изменений: {{ $configurationReview['assortment_counts']['preserved'] }}.</p>
                    <p>Безопасное выполнение: {{ $configurationReview['execution_allowed'] ? 'допустимо в проверенной области' : 'заблокировано' }}.</p>
                @elseif (($configurationReview['mode'] ?? null) === 'safe_partial')
                    <p>Будет обработана только подтверждённая область. Остальные товары получат постоянную защиту. Глобальное архивирование отключено.</p>
                    @foreach ($configurationReview['counts'] ?? [] as $name => $count) <p>{{ $name }}: {{ $count }}</p> @endforeach
                @else
                    <p>Это предпросмотр конфигураций CSV. Он не прогнозирует количество создаваемых или отключаемых товарных вариантов.</p>
                @endif
                @if (isset($configurationReview['variant_counts']))
                    <p>Варианты: создать {{ $configurationReview['variant_counts']['variants_create'] }},
                        обновить {{ $configurationReview['variant_counts']['variants_update'] }},
                        вывести из продажи {{ $configurationReview['variant_counts']['variants_retire'] }},
                        Изменения цен вариантов: {{ $configurationReview['variant_counts']['variant_prices_change'] }}.</p>
                @endif
                <p>Добавляемые конфигурации: {{ $configurationReview['detail_counts']['added'] }};
                    Отключаемые конфигурации: {{ $configurationReview['detail_counts']['retired'] }};
                    Восстанавливаемые конфигурации: {{ $configurationReview['detail_counts']['reactivated'] }};
                    Изменения цен конфигураций: {{ $configurationReview['detail_counts']['price_conflicts'] }}.</p>
                <p>Новых автомобильных идентичностей: {{ $configurationReview['detail_counts']['new_vehicle_identities'] }}.
                    Ожидают решения: {{ $configurationReview['pending_vehicles'] }}.</p>
                <p>Подтверждены: {{ $configurationReview['approved_vehicles'] ?? 0 }};
                    пропущены вручную: {{ $configurationReview['skipped_vehicles'] ?? 0 }};
                    проблемных записей: {{ $configurationReview['problem_records'] ?? 0 }}.</p>
                @if ($configurationReview['pending_vehicles'] > 0)
                    <x-filament::button wire:click="approvePendingVehicles({{ $configurationReview['preview_id'] }}, {{ $configurationReview['revision'] }}, '{{ $configurationReview['confirmation'] }}')"
                        wire:loading.attr="disabled"
                        wire:confirm="Подтвердить все новые автомобили без решения ({{ $configurationReview['pending_vehicles'] }})? Индивидуальные пропуски сохранятся. План будет пересчитан в очереди.">
                        Подтвердить все новые автомобили без решения ({{ $configurationReview['pending_vehicles'] }})
                    </x-filament::button>
                @endif
                @foreach ($this->previewRows('new_vehicle_identities', $vehiclePage) as $identity)
                    <fieldset wire:key="vehicle-{{ $configurationReview['revision'] }}-{{ $identity['key'] }}" class="rounded border p-3">
                        <legend>{{ implode(' / ', $identity['vehicle']) }} (строки {{ implode(', ', $identity['rows']) }})</legend>
                        <label><input type="radio" wire:model="newVehicleDecisions.{{ $identity['key'] }}" value="approve" @checked(($newVehicleDecisions[$identity['key']] ?? $identity['decision']) === 'approve')> Создать этот автомобиль</label>
                        <label><input type="radio" wire:model="newVehicleDecisions.{{ $identity['key'] }}" value="skip" @checked(($newVehicleDecisions[$identity['key']] ?? $identity['decision']) === 'skip')> Пропустить этот автомобиль</label>
                    </fieldset>
                @endforeach
                @if ($configurationReview['detail_counts']['new_vehicle_identities'] > 0)
                    <div class="flex gap-3">
                        <x-filament::button color="gray" :disabled="$vehiclePage <= 1" wire:click="changeVehiclePage({{ $vehiclePage - 1 }})">Предыдущие автомобили</x-filament::button>
                        <span>Страница {{ $vehiclePage }}</span>
                        <x-filament::button color="gray" :disabled="$vehiclePage * 25 >= $configurationReview['detail_counts']['new_vehicle_identities']" wire:click="changeVehiclePage({{ $vehiclePage + 1 }})">Следующие автомобили</x-filament::button>
                        <x-filament::button color="gray" wire:click="saveVehicleDecisions">Сохранить индивидуальные решения</x-filament::button>
                    </div>
                    <x-filament::button color="gray" wire:click="recalculateVehicleDecisions">Пересчитать план с выбранными решениями</x-filament::button>
                    <p>Решения сохраняются при переходе между страницами. После выбора пересчитайте план перед подтверждением.</p>
                @endif
                <div>
                    <label>Подробный отчёт
                        <select wire:model.live="detailKind" wire:change="$set('detailPage', 1)">
                            @foreach (['errors' => 'Ошибки и пропуски', 'preserved_details' => 'Сохранённые товары', 'bindings' => 'Соответствия типов', 'added' => 'Добавляемые конфигурации', 'retired' => 'Отключаемые конфигурации', 'reactivated' => 'Восстанавливаемые конфигурации', 'price_conflicts' => 'Изменения цен конфигураций'] as $kind => $label)
                                <option value="{{ $kind }}">{{ $label }} ({{ $configurationReview['detail_counts'][$kind] }})</option>
                            @endforeach
                        </select>
                    </label>
                    @foreach ($this->previewRows($detailKind) as $item)
                        <p class="break-words text-sm">{{ json_encode($item, JSON_UNESCAPED_UNICODE) }}</p>
                    @endforeach
                    <div class="flex gap-3">
                        <x-filament::button color="gray" :disabled="$detailPage <= 1" wire:click="$set('detailPage', {{ max(1, $detailPage - 1) }})">Предыдущая страница отчёта</x-filament::button>
                        <span>Страница {{ $detailPage }}</span>
                        <x-filament::button color="gray" :disabled="$detailPage * 25 >= ($configurationReview['detail_counts'][$detailKind] ?? 0)" wire:click="$set('detailPage', {{ $detailPage + 1 }})">Следующая страница отчёта</x-filament::button>
                    </div>
                </div>
                @if ($detailKind === 'bindings' && $this->typeBindingChoices())
                    <p>Подтвердите точное соответствие обозначения источника существующему типу или применимость его конфигураций. Файлы не изменяются.</p>
                    @foreach ($this->typeBindingChoices() as $key => $label)
                        <div wire:key="binding-{{ $key }}">
                            <span>{{ $label }}</span>
                            <select wire:model="typeBindingSelections.{{ $key }}">
                                <option value="">Выберите полный тип</option>
                                @foreach ($this->typeBindingOptions() as $id => $title) <option value="{{ $id }}">{{ $title }}</option> @endforeach
                            </select>
                            <x-filament::button color="gray" wire:click="approveTypeBinding('{{ $key }}')" wire:confirm="Подтвердить соответствие?">Подтвердить это соответствие</x-filament::button>
                            <select multiple wire:model="configurationTargetSelections.{{ $key }}">
                                @foreach ($this->typeBindingOptions() as $id => $title) <option value="{{ $id }}">{{ $title }}</option> @endforeach
                            </select>
                            <x-filament::button color="gray" wire:click="approveConfigurationTargets('{{ $key }}')" wire:confirm="Подтвердить применимость конфигураций?">Подтвердить применимость конфигураций</x-filament::button>
                        </div>
                    @endforeach
                @endif
                <p class="break-all text-xs">CSV SHA-256: {{ $configurationReview['csv_sha256'] }}</p>
                <div class="flex flex-wrap gap-3">
                    <x-filament::button :disabled="!$this->vehicleDecisionsReady() || !($configurationReview['schema_ready'] ?? true) || !($configurationReview['execution_allowed'] ?? $configurationReview['valid'] ?? true)" wire:click="confirmConfigurationImport" wire:loading.attr="disabled" wire:confirm="Подтвердить показанный план? Перед запуском он будет повторно проверен в фоне.">Подтвердить изменения CSV и запустить</x-filament::button>
                    <x-filament::button color="gray" wire:click="retryPreview">Обновить предпросмотр</x-filament::button>
                    <x-filament::button color="gray" wire:click="downloadPreviewErrors">Скачать ошибки предпросмотра CSV</x-filament::button>
                </div>
            @endif
        </div>
    </x-filament::section>
@endif
