<section class="cms-editor"
         data-status="{{ $status }}"
         data-active-pane="{{ $activePane }}"
         data-focus="{{ $focusControl }}"
         data-focus-instance="{{ $focusInstance ?? '' }}">
@if ($form !== null)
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
            @if ($hasUnsavedChanges)
                <p role="status">Есть несохранённые изменения</p>
            @endif
            @if (!empty($announcements))
                <div role="status" aria-live="polite" class="cms-editor__announcements">{{ end($announcements) }}</div>
            @endif
        </header>

        @if ($form->kind->value === 'page')
            <fieldset aria-label="Адрес и SEO">
                <label>Название <input name="page-title" value="{{ $form->seo['title'] ?? '' }}" wire:change="setPageMetadata('title', $event.target.value)"></label>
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
                <label>Slug <input name="page-slug" value="{{ $form->slug }}" wire:change="setPageMetadata('slug', $event.target.value)"></label>
                <label>Description <textarea name="page-description" wire:change="setPageMetadata('description', $event.target.value)">{{ $form->seo['description'] ?? '' }}</textarea></label>
                <label><input type="checkbox" name="page-index" @checked($form->seo['index'] ?? false) wire:change="setPageMetadata('index', $event.target.checked)"> Разрешить индексацию</label>
            </fieldset>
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
                               wire:change="setSectionField('{{ $fieldId }}', $event.target.value)"
                               tabindex="0">
                    </div>
                @endforeach
                <button type="button" wire:click="computeSectionImpact" data-action="compute-impact" tabindex="0">Рассчитать масштаб</button>
            </div>
        @else
            <div class="cms-editor__slots" @if ($activePane === 'preview') data-pane-hidden="true" @endif>
                @foreach ($form->slots as $slotName => $items)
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
                                                wire:change="setVariant('{{ $slotName }}', '{{ $inst }}', $event.target.value)"
                                                tabindex="0">
                                            <option value="default" @selected($variantVal === 'default')>default</option>
                                            <option value="compact" @selected($variantVal === 'compact')>compact</option>
                                        </select>
                                    </label>
                                    <button type="button" wire:click="moveBlock('{{ $slotName }}', '{{ $inst }}', -1)" data-move="up" aria-label="Выше" tabindex="0">Выше</button>
                                    <button type="button" wire:click="moveBlock('{{ $slotName }}', '{{ $inst }}', 1)" data-move="down" aria-label="Ниже" tabindex="0">Ниже</button>
                                    <button type="button" wire:click="copyBlock('{{ $slotName }}', '{{ $inst }}')" data-action="copy" aria-label="Копия" tabindex="0">Копия</button>
                                    <button type="button" wire:click="removeBlock('{{ $slotName }}', '{{ $inst }}')" data-action="delete" aria-label="Удалить" tabindex="0">Удалить</button>
                                    @foreach ($item['fields'] ?? [] as $fieldId => $field)
                                        @php
                                            $origin = $field['origin'] ?? [];
                                            $source = $origin['source'] ?? 'schema';
                                            $locked = (bool) ($origin['locked'] ?? false);
                                            $afterReset = $origin['afterReset']['value'] ?? null;
                                            $inputVal = is_scalar($field['value']) ? (string) $field['value'] : json_encode($field['value'], JSON_UNESCAPED_UNICODE);
                                            $inputType = is_int($field['value']) ? 'number' : 'text';
                                            $inputId = 'field-'.$inst.'-'.$fieldId;
                                        @endphp
                                        <div class="cms-editor__field" data-field="{{ $fieldId }}" data-mode="{{ $field['mode'] }}">
                                            <label for="{{ $inputId }}">{{ $fieldId }}</label>
                                            <input id="{{ $inputId }}"
                                                   type="{{ $inputType }}"
                                                   name="fields[{{ $inst }}][{{ $fieldId }}]"
                                                   value="{{ $inputVal }}"
                                                   data-input="{{ $inst }}.{{ $fieldId }}"
                                                   wire:change="setLocalField('{{ $inst }}', '{{ $fieldId }}', $event.target.value, 'local')"
                                                   @disabled($locked)
                                                   tabindex="0">
                                            @if ($locked)
                                                <span class="cms-editor__badge">Задано в коде</span>
                                            @elseif ($source === 'local')
                                                <span class="cms-editor__badge">Только здесь</span>
                                                @if ($afterReset !== null)
                                                    <button type="button" wire:click="resetField('{{ $inst }}', '{{ $fieldId }}')" data-reset="{{ $fieldId }}" tabindex="0">Сбросить до {{ $afterReset }}</button>
                                                @endif
                                            @else
                                                <span class="cms-editor__badge">Из {{ $source }}</span>
                                            @endif
                                        </div>
                                    @endforeach
                                </li>
                            @endif
                        @endforeach
                    </ol>
                @endforeach
                <button type="button" data-action="add-block" tabindex="0">+ Добавить блок</button>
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
            @if ($selectedTarget !== null && $selectedTarget->matched)
                <p class="cms-editor__selected-target" data-selected-target="{{ $selectedTarget->instance }}.{{ $selectedTarget->fieldId }}">
                    Выбрано: {{ $selectedTarget->instance }}.{{ $selectedTarget->fieldId }}
                </p>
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
