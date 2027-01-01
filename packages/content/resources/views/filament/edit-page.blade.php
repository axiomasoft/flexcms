<section class="cms-editor"
         x-on:focus-page-error.self="$nextTick(() => $el.querySelector('[data-page-metadata] [aria-invalid=true]')?.focus())"
         data-status="{{ $status }}"
         data-active-pane="{{ $activePane }}"
         data-focus="{{ $focusControl }}"
         data-focus-instance="{{ $focusInstance ?? '' }}">
@if (isset($page->conflictDetails['fields']))
    @php
        $review = $page->conflictDetails;
        $display = static fn ($value) => is_string($value) && $value !== '' ? $value : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    @endphp
    <section aria-labelledby="draft-conflict">
        <h1 id="draft-conflict">Черновик изменён в другой вкладке</h1>
        @if ($page->dirtySlotValues !== [])
            <p role="status">Изменения расширений останутся в форме. После сравнения проверьте их и сохраните отдельно.</p>
        @endif
        @if ($review['code'] === 'impact_changed')
            <p role="alert">Область изменения или версия черновика изменилась. Сравните поля и подтвердите выбор заново.</p>
        @endif
        @forelse ($review['fields'] as $index => $row)
            <fieldset wire:key="conflict-{{ $review['version'] }}-{{ $index }}">
                <legend>{{ $row['instance'] }}.{{ $row['fieldId'] }} · {{ $row['overlap'] ? 'Конфликт поля' : 'Независимая правка' }}</legend>
                <dl>
                    <dt>Исходное значение d{{ $review['from'] }}</dt>
                    <dd>{{ $display($row['base']['value']) }} @if ($row['base']['mode'] === 'inherit') (унаследовано) @endif</dd>
                    <dt>Сейчас d{{ $review['version'] }}</dt>
                    <dd>{{ $display($row['current']['value']) }} @if ($row['current']['mode'] === 'inherit') (унаследовано) @endif</dd>
                    <dt>Моя правка</dt>
                    <dd>{{ $row['op']['op'] === 'reset_field' ? 'Сбросить локальное значение' : $display($row['mine']) }}</dd>
                </dl>
                @foreach (['current' => 'Оставить текущее', 'mine' => 'Перенести моё'] as $choice => $label)
                    @php
                        $chosen = ($review['choices'][$index] ?? null) === $choice;
                    @endphp
                    <button type="button" wire:click="chooseConflict({{ $index }}, @js($choice))"
                        aria-pressed="{{ $chosen ? 'true' : 'false' }}">{{ $label }}{{ $chosen ? ' ✓' : '' }}</button>
                @endforeach
            </fieldset>
        @empty
            <p>Нет правок для переноса.</p>
        @endforelse
        @if ($review['plan'] !== null)
            <aside aria-live="polite">
                <h2>Область изменения d{{ $review['version'] }}</h2>
                @forelse ($review['plan']['impact'] as $effect)
                    <p>{{ $effect['summary'] }}</p>
                    @foreach ($effect['placements'] as $placement)
                        <p>{{ $placement['nodeId'] }} · {{ implode(' → ', $placement['instanceChain']) }} · {{ $placement['changed'] ? 'Изменится' : 'Без изменений' }}</p>
                    @endforeach
                @empty
                    <p>Все текущие значения останутся без изменений.</p>
                @endforelse
                <button type="button" wire:click="confirmConflict(@js($review['plan']['key']))" wire:loading.attr="disabled">Подтвердить область и выбор</button>
            </aside>
        @endif
        <button type="button" wire:click="discardUnsaved">Отменить перенос и открыть текущий черновик</button>
    </section>
@elseif ($form !== null)
    @if ($page->imageTarget !== null)
        <section role="region" aria-label="Библиотека изображений" data-media-library>
            <label>Альтернативный текст для этого размещения <input wire:model="imageAlt" maxlength="512"></label>
            <label><input type="checkbox" wire:model="imageDecorative"> Декоративное изображение</label>
            <input type="file" wire:model="mediaFile" accept="image/jpeg,image/png" aria-label="Загрузить изображение">
            <button type="button" wire:click="uploadImage">Загрузить</button>
            @if ($page->uploadedImage !== null)
                <button type="button" wire:click="chooseImage(@js($page->uploadedImage))">Выбрать загруженное изображение</button>
            @endif
            @php
                $library = $page->imageSourcePage();
                $canManageImages = $page->canManageImages();
            @endphp
            @foreach ($library['items'] as $source)
                <div data-media-source="{{ $source['fileId'] }}">
                    @if ($source['thumbnail']) <img src="{{ $source['thumbnail'] }}" alt="" loading="lazy"> @endif
                    <button type="button" wire:click="chooseImage(@js($source['fileId']))">Выбрать изображение {{ $loop->iteration }}</button>
                    @if ($canManageImages)
                        <button type="button" wire:click="reviewImageUses(@js($source['fileId']))">Места использования и отзыв</button>
                    @endif
                </div>
            @endforeach
            @if ($page->imageAfter !== null)
                <button type="button" wire:click="firstImages">В начало библиотеки</button>
            @endif
            @if ($library['next'] !== null)
                <button type="button" wire:click="nextImages">Следующие изображения</button>
            @endif
            @if ($page->reviewedImage !== null)
                <p>Отзыв использования закроет его во всех удержанных версиях. Отзыв источника закроет все его использования.</p>
                @forelse ($page->reviewedImageUses() as $use)
                    <div data-active-image-use="{{ $use['placement']['id'] }}">
                        @foreach ($use['locations'] as $location)
                            <p>{{ $location['nodeId'] }} · {{ $location['locale'] }} · {{ $location['instance'] }} · {{ $location['slot'] }}</p>
                        @endforeach
                        <button type="button" wire:click="revokeImageUse(@js($use['placement']['id']))" wire:confirm="Отозвать это использование?">Отозвать использование</button>
                        <button type="button" wire:click="revokeImageUse(@js($use['placement']['id']), true)" wire:confirm="Отозвать все использования источника?">Отозвать источник</button>
                    </div>
                @empty
                    <p>Нет действующих опубликованных размещений.</p>
                @endforelse
            @endif
        </section>
    @endif
    <form class="cms-editor__form" wire:submit.prevent="save" data-editor-form="true">
        <header class="cms-editor__bar">
            <h1>{{ $form->nodeId }} · Черновик d{{ $form->expectedVersion }}</h1>
            <div class="cms-editor__actions" role="toolbar" aria-label="Действия редактора">
                <button type="submit" data-action="save" tabindex="0">Сохранить</button>
                <button type="button" wire:click="preview" data-action="preview" tabindex="0">Предпросмотр</button>
                <button type="button" wire:click="discardUnsaved" data-action="discard" tabindex="0">Отменить несохранённое</button>
                @if ($form->expectedVersion > 0)
                    <button type="button" wire:click="discardDraft" wire:confirm="Отказаться от сохранённого черновика?" data-action="discard-draft">Отказаться от черновика</button>
                @endif
                <button type="button" wire:click="switchPane('form')" data-action="pane-form" tabindex="0">Форма</button>
                <button type="button" wire:click="switchPane('preview')" data-action="pane-preview" tabindex="0">Режим превью</button>
            </div>
            @if ($status === 'stale' && $page->dirtySlotValues !== [])
                <p role="alert">Черновик изменён в другой вкладке. Сравните значения SEO и нажмите «Сохранить» ещё раз или отмените несохранённое.</p>
            @endif
            @foreach ($page->pendingLocalEdits as $edit)
                @if ($edit['kind'] === 'unplaced')
                    <p role="alert">Блок удалён. Скопируйте значение поля «{{ $edit['fieldId'] }}» перед отменой несохранённых изменений
                        <code>{{ json_encode($edit['value'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</code>
                    </p>
                @endif
            @endforeach
            @if ($hasUnsavedChanges)
                <p role="status">Есть несохранённые изменения</p>
            @endif
            @if (!empty($announcements))
                <div role="status" aria-live="polite" class="cms-editor__announcements">{{ end($announcements) }}</div>
            @endif
        </header>

        @if ($form->kind->value === 'page')
            {{-- Remount uncontrolled inputs on discard or commit, while preserving typing during edits. --}}
            <fieldset wire:key="metadata-{{ $page->saveKey }}" data-page-metadata aria-label="Адрес и SEO">
                @php
                    $invalid = array_column($page->fieldErrors ?? [], 'field');
                    $pendingSeo = $page->dirtySlotValues['seo'] ?? [];
                    $title = array_key_exists('metaTitle', $pendingSeo) ? $pendingSeo['metaTitle'] : ($form->seo['title'] ?? null);
                    $description = array_key_exists('metaDescription', $pendingSeo) ? $pendingSeo['metaDescription'] : ($form->seo['description'] ?? null);
                @endphp
                <label>Название
                    @if (array_key_exists('metaTitle', $pendingSeo))
                        <span>Сохранено сейчас {{ $slotValues['seo']['metaTitle'] ?? '—' }}</span>
                    @endif
                    <input name="page-title" value="{{ is_string($title) ? $title : '' }}"
                        @if (in_array('seo.title', $invalid, true)) aria-invalid="true" aria-describedby="page-title-error" @endif
                        wire:change="setPageMetadata('title', $event.target.value)">
                </label>
                @if (in_array('seo.title', $invalid, true))
                    <p id="page-title-error" role="alert">Укажите название длиной до {{ \Flex\Content\Editing\PageMetadataInput::TITLE_LIMIT }} символов.</p>
                @endif
                <label>Родитель <select name="page-parent" wire:change="setPageMetadata('parentId', $event.target.value)">
                    <option value="">Без родителя</option>
                    @foreach ($navigationTargets as $target)
                        @if ($target['nodeId'] !== $form->nodeId)
                            <option value="{{ $target['nodeId'] }}" @selected($form->parentId === $target['nodeId'])>{{ $target['title'] }}</option>
                        @endif
                    @endforeach
                </select></label>
                <button type="button" wire:click="chooseHome">Сделать главной (адрес /)</button>
                <button type="button" wire:click="openMenu">Открыть меню</button>
                <label>Slug
                    <input name="page-slug" value="{{ $form->slug }}"
                        @if (in_array('slug', $invalid, true)) aria-invalid="true" aria-describedby="page-slug-error" @endif
                        wire:change="setPageMetadata('slug', $event.target.value)">
                </label>
                @if (in_array('slug', $invalid, true))
                    <p id="page-slug-error" role="alert">Укажите от 1 до {{ \Flex\Content\Editing\PageMetadataInput::SLUG_LIMIT }} символов. Используйте буквы, цифры и дефис.</p>
                @endif
                <label>Описание
                    @if (array_key_exists('metaDescription', $pendingSeo))
                        <span>Сохранено сейчас {{ $slotValues['seo']['metaDescription'] ?? '—' }}</span>
                    @endif
                    <textarea name="page-description"
                        @if (in_array('seo.description', $invalid, true)) aria-invalid="true" aria-describedby="page-description-error" @endif
                        wire:change="setPageMetadata('description', $event.target.value)">{{ is_string($description) ? $description : '' }}</textarea>
                </label>
                @if (in_array('seo.description', $invalid, true))
                    <p id="page-description-error" role="alert">Укажите описание длиной до {{ \Flex\Content\Editing\PageMetadataInput::DESCRIPTION_LIMIT }} символов.</p>
                @endif
                <label><input type="checkbox" name="page-index" @checked($form->seo['index'] ?? false) wire:change="setPageMetadata('index', $event.target.checked)"> Разрешить индексацию</label>
            </fieldset>
        @endif
        @if (!empty($mountedSlots))
            <section class="cms-editor__slots-ext" data-slot-region="content.document.edit" aria-label="Расширения редактора">
                @foreach ($mountedSlots as $slotContribution)
                    @php
                        $slotKey = $slotContribution->slotKey();
                        $pending = $page->dirtySlotValues[$slotKey] ?? [];
                        $slotData = array_replace($slotValues[$slotKey] ?? [], $pending);
                    @endphp
                    <fieldset data-slot-key="{{ $slotKey }}" wire:key="slot-{{ $slotKey }}-{{ $page->saveKey }}">
                        <legend>{{ $slotContribution->labelKey ?? $slotKey }}</legend>
                        @foreach ($slotData as $fieldName => $fieldVal)
                            @continue($form->kind->value === 'page' && $slotKey === 'seo' && in_array($fieldName, \Flex\Content\Editing\PageMetadataController::SEO_SLOTS, true))
                            <label>
                                {{ $fieldName }}
                                @if (array_key_exists($fieldName, $pending))
                                    <span>Сохранено сейчас {{ $slotValues[$slotKey][$fieldName] ?? '—' }}</span>
                                @endif
                                <input
                                    type="text"
                                    name="slots[{{ $slotKey }}][{{ $fieldName }}]"
                                    value="{{ is_scalar($fieldVal) ? (string) $fieldVal : '' }}"
                                    wire:change="setSlotField(@js($slotKey), @js($fieldName), $event.target.value)"
                                >
                            </label>
                        @endforeach
                    </fieldset>
                @endforeach
            </section>
        @endif
        @if ($form->kind->value === 'menu')
            <fieldset aria-label="Меню сайта">
                <ol>
                    @foreach ($form->menuItems as $index => $item)
                        <li>
                            <label>Название <input value="{{ $item['label'] ?? '' }}" wire:change="setMenuItem({{ $index }}, 'label', $event.target.value)"></label>
                            <label>Страница <select wire:change="setMenuItem({{ $index }}, 'nodeId', $event.target.value)">
                                <option value="">Выберите страницу</option>
                                @foreach ($navigationTargets as $target)
                                    <option value="{{ $target['nodeId'] }}" @selected(($item['nodeId'] ?? null) === $target['nodeId'])>{{ $target['title'] }}</option>
                                @endforeach
                            </select></label>
                            <label>HTTPS ссылка <input value="{{ $item['href'] ?? '' }}" wire:change="setMenuItem({{ $index }}, 'href', $event.target.value)"></label>
                            <button type="button" wire:click="moveMenuItem({{ $index }}, -1)">Выше</button>
                            <button type="button" wire:click="moveMenuItem({{ $index }}, 1)">Ниже</button>
                            <button type="button" wire:click="removeMenuItem({{ $index }})">Удалить</button>
                        </li>
                    @endforeach
                </ol>
                <button type="button" wire:click="addMenuItem">Добавить ссылку</button>
            </fieldset>
        @endif
        @if ($form->kind->value === 'section' || !empty($form->sectionValues))
            <div class="cms-editor__section" data-section="{{ $form->nodeId }}" @if ($activePane === 'preview') data-pane-hidden="true" @endif>
                @foreach ($form->sectionValues as $fieldId => $fieldValue)
                    @php
                        $sectionInputId = 'section-'.$form->nodeId.'-'.$fieldId;
                        $sectionInputType = is_int($fieldValue) ? 'number' : 'text';
                        $sectionInputVal = is_bool($fieldValue)
                            ? ($fieldValue ? 'true' : 'false')
                            : (is_scalar($fieldValue) ? (string) $fieldValue : ($fieldValue === null ? '' : json_encode($fieldValue, JSON_UNESCAPED_UNICODE)));
                    @endphp
                    <div class="cms-editor__field" data-section-field="{{ $fieldId }}">
                        <label for="{{ $sectionInputId }}">{{ $fieldId }}</label>
                        <input id="{{ $sectionInputId }}"
                               type="{{ $sectionInputType }}"
                               name="sectionValues[{{ $fieldId }}]"
                               value="{{ $sectionInputVal }}"
                               data-section-input="{{ $form->nodeId }}.{{ $fieldId }}"
                               wire:change="setSectionField(@js($fieldId), $event.target.value)"
                               tabindex="0">
                    </div>
                @endforeach
                <button type="button" wire:click="computeSectionImpact" data-action="compute-impact" tabindex="0">Рассчитать масштаб</button>
            </div>
        @else
            <div class="cms-editor__slots" @if ($activePane === 'preview') data-pane-hidden="true" @endif>
                @php
                    $availableSections = $page->availableSections();
                    $blockPaletteHelper = app(\Flex\Content\Editing\BlockPalette::class);
                @endphp
                @foreach ($form->slots as $slotName => $items)
                    @php
                        $palette = $page->blockPalette($slotName);
                    @endphp
                    <fieldset data-block-palette="{{ $slotName }}">
                        <legend>Добавить блок · {{ $slotName }}</legend>
                        @foreach ($palette as $blockType => $descriptor)
                            <button type="button" data-add-type="{{ $blockType }}" wire:click="addBlock(@js($slotName), @js($blockType))">+ {{ $blockType }}</button>
                        @endforeach
                        @foreach ($availableSections as $sectionId => $section)
                            <details data-section-choice="{{ $sectionId }}">
                                <summary>Общая секция {{ $sectionId }}</summary>
                                @foreach ($palette as $blockType => $descriptor)
                                    @if ($blockPaletteHelper->compatible($descriptor, $section['values']))
                                    <button type="button" wire:click="addBlock(@js($slotName), @js($blockType), @js($sectionId))">{{ $blockType }}</button>
                                    @endif
                                @endforeach
                            </details>
                        @endforeach
                    </fieldset>
                    <ol class="cms-editor__list" data-slot="{{ $slotName }}">
                        @foreach ($items as $idx => $item)
                            @if (($item['action'] ?? 'keep') !== 'delete')
                                @php
                                    $inst = (string) ($item['instance'] ?? '');
                                    $variantVal = (string) ($item['variant'] ?? 'default');
                                    $isFocused = $focusInstance === $inst;
                                @endphp
                                <li class="cms-editor__block"
                                    data-instance="{{ $inst }}"
                                    data-focused="{{ $isFocused ? 'true' : 'false' }}"
                                    tabindex="0">
                                    <span class="cms-editor__block-type">{{ $item['type'] }}</span>
                                    <label class="cms-editor__variant">
                                        <span>Вариант</span>
                                        <select name="variants[{{ $inst }}]"
                                                data-variant-select="{{ $inst }}"
                                                wire:change="setVariant(@js($slotName), @js($inst), $event.target.value)"
                                                tabindex="0">
                                            @foreach ($palette[$item['type']]['allowedVariants'] ?? [] as $allowedVariant)
                                                <option value="{{ $allowedVariant }}" @selected($variantVal === $allowedVariant)>{{ $allowedVariant }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <button type="button" wire:click="moveBlock(@js($slotName), @js($inst), -1)" data-move="up" aria-label="Выше" tabindex="0">Выше</button>
                                    <button type="button" wire:click="moveBlock(@js($slotName), @js($inst), 1)" data-move="down" aria-label="Ниже" tabindex="0">Ниже</button>
                                    @if (!in_array($item['action'] ?? 'keep', ['add', 'copy'], true))
                                        <button type="button" wire:click="copyBlock(@js($slotName), @js($inst))" data-action="copy" aria-label="Копия" tabindex="0">Копия</button>
                                    @else
                                        <button type="button" data-action="copy" disabled aria-disabled="true">Сохраните блок перед копированием</button>
                                    @endif
                                    <button type="button" wire:click="removeBlock(@js($slotName), @js($inst))" data-action="delete" aria-label="Удалить" tabindex="0">Удалить</button>
                                    @if (($item['action'] ?? 'keep') === 'keep')
                                        <button type="button" wire:click="createSharedSection(@js($slotName), @js($inst))" data-action="create-section">Сохранить как общую секцию</button>
                                        @if ($item['preset'] !== null)
                                            <button type="button" wire:click="detachBlock(@js($slotName), @js($inst))" data-action="detach">Отделить локальную копию</button>
                                        @endif
                                    @endif
                                    @include('content::filament.block-fields', ['block' => $item])
                                </li>
                            @endif
                        @endforeach
                    </ol>
                @endforeach

            </div>
        @endif
    </form>

    @if ($impactSummary !== null)
        <aside class="cms-editor__impact" data-scope-confirmed="{{ $scopeConfirmed ? '1' : '0' }}" aria-label="Подтверждение масштаба">
            <h2>Масштаб изменения секции {{ $impactSummary['section'] }}</h2>
            <p class="cms-editor__impact-summary">{{ $impactSummary['summary'] }}</p>
            <ul class="cms-editor__impact-list">
                @foreach ($impactSummary['affectedPlacements'] ?? [] as $ap)
                    @php
                        $beforeText = is_bool($ap['before']) ? ($ap['before'] ? 'true' : 'false') : ($ap['before'] === null ? 'null' : (string) $ap['before']);
                        $afterText = is_bool($ap['after']) ? ($ap['after'] ? 'true' : 'false') : ($ap['after'] === null ? 'null' : (string) $ap['after']);
                    @endphp
                    <li data-impact-placement="{{ $ap['nodeId'] }}:{{ $ap['instance'] }}">
                        {{ $ap['slug'] }} · {{ implode(' → ', $ap['instanceChain']) }} ({{ $beforeText }} → {{ $afterText }})
                    </li>
                @endforeach
            </ul>
            @if (!empty($impactSummary['exceptions']))
                <ul class="cms-editor__impact-exceptions" aria-label="Исключения">
                    @foreach ($impactSummary['exceptions'] as $ex)
                        @php
                            $exVal = is_bool($ex['effectiveValue']) ? ($ex['effectiveValue'] ? 'true' : 'false') : ($ex['effectiveValue'] === null ? 'null' : (string) $ex['effectiveValue']);
                        @endphp
                        <li data-impact-exception="{{ $ex['nodeId'] }}:{{ $ex['instance'] }}">
                            {{ $ex['slug'] }} · {{ implode(' → ', $ex['instanceChain']) }} · оставлено {{ $exVal }} ({{ $ex['reason'] }})
                        </li>
                    @endforeach
                </ul>
            @endif
            <button type="button" wire:click="confirmScope" data-action="confirm-scope" tabindex="0">Подтвердить масштаб</button>
            @if ($scopeConfirmed)
                <p role="status" data-scope-status="confirmed">Масштаб подтверждён</p>
            @endif
        </aside>
    @endif

    @if ($activePreview !== null)
        <aside class="cms-editor__preview"
               data-preview-pane="true"
               data-preview-url="{{ $activePreview->previewUrl }}"
               data-preview-version="d{{ $activePreview->draftVersion }}"
               aria-label="Предпросмотр">
            <iframe title="Предпросмотр {{ $form->nodeId }}" src="{{ $activePreview->previewUrl }}" sandbox="allow-same-origin"></iframe>
            <nav aria-label="Выбрать поле с клавиатуры">
                @foreach ($page->selectionChoices as $marker => $label)
                    <button type="button" wire:click="selectField(@js($marker))" data-select-marker="{{ $marker }}"
                            aria-pressed="{{ $page->selectedMarker === $marker ? 'true' : 'false' }}">{{ $label }}</button>
                @endforeach
            </nav>
            @if ($selectedTarget !== null && $selectedTarget->matched)
                <p class="cms-editor__selected-target" data-selected-target="{{ $selectedTarget->instance }}.{{ $selectedTarget->fieldId }}">
                    Выбрано: {{ implode(' → ', $selectedTarget->instanceChain) }}.{{ $selectedTarget->fieldId }}
                    · Слой: <mark>{{ $selectedTarget->layer }}</mark>
                    @if ($selectedTarget->itemKey !== null) · Строка: {{ $selectedTarget->itemKey }} @endif
                </p>
                @if ($selectedTarget->editable)
                    <label>Новое значение <input wire:model="selectionValue" aria-label="Новое значение выбранного поля"></label>
                    <button type="button" wire:click="prepareSelectedEdit(false)">Только выбранный экземпляр</button>
                    <button type="button" wire:click="prepareSelectedEdit(true)">Изменить общую секцию</button>
                @endif
            @endif
            @if ($page->selectedEdit !== null)
                <section role="region" aria-label="Подтвердить изменение выбранного поля">
                    @if ($page->selectedEdit['section'] !== null)
                        <p>{{ $page->selectedEdit['impact']['summary'] }}</p>
                        @foreach ($page->selectedEdit['impact']['affectedPlacements'] as $affected)
                            <p>{{ $affected['slug'] }} [{{ $affected['nodeId'] }}] · {{ $affected['changed'] ? 'Изменится' : 'Локальное исключение / без изменения' }} · {{ implode(' → ', $affected['instanceChain']) }}</p>
                        @endforeach
                    @else
                        <p>Только выбранный экземпляр {{ $page->selectedEdit['instance'] }}.{{ $page->selectedEdit['field'] }}</p>
                    @endif
                    <button type="button" wire:click="confirmSelectedEdit">Подтвердить и сохранить</button>
                    <button type="button" wire:click="cancelSelectedEdit">Отменить изменение</button>
                </section>
            @endif
        </aside>
    @endif
@elseif (!empty($menuRevisions))
    <label>Сохранённая ревизия меню
        <select wire:change="selectMenuRevision(Number($event.target.value))">
            <option value="">Выберите ревизию</option>
            @foreach ($menuRevisions as $revision)
                <option value="{{ $revision }}">r{{ $revision }}</option>
            @endforeach
        </select>
    </label>
    <p>Выберите ревизию, исправьте ссылки при необходимости и сохраните новый черновик.</p>
@else
    <p role="alert">Доступ ограничен</p>
@endif
</section>
