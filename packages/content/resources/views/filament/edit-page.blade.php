<section class="cms-editor" data-status="{{ $status }}" data-active-pane="{{ $activePane }}" data-focus="{{ $focusControl }}">
@if ($form !== null)
    <header class="cms-editor__bar">
        <h1>{{ $form->nodeId }} · Черновик d{{ $form->expectedVersion }}</h1>
        <div class="cms-editor__actions" role="toolbar" aria-label="Действия редактора">
            <button type="button" data-action="save" tabindex="0">Сохранить</button>
            <button type="button" data-action="preview" tabindex="0">Предпросмотр</button>
            <button type="button" data-action="discard" tabindex="0">Отменить несохранённое</button>
        </div>
        @if ($hasUnsavedChanges)
            <p role="status">Есть несохранённые изменения</p>
        @endif
    </header>

    <div class="cms-editor__slots">
        @foreach ($form->slots as $slotName => $items)
            <ol class="cms-editor__list" data-slot="{{ $slotName }}">
                @foreach ($items as $idx => $item)
                    @if (($item['action'] ?? 'keep') !== 'delete')
                        <li class="cms-editor__block" data-instance="{{ $item['instance'] }}" tabindex="0">
                            <span class="cms-editor__block-type">{{ $item['type'] }}</span>
                            <button type="button" data-move="up" aria-label="Выше" tabindex="0">Выше</button>
                            <button type="button" data-move="down" aria-label="Ниже" tabindex="0">Ниже</button>
                            <button type="button" data-action="copy" aria-label="Копия" tabindex="0">Копия</button>
                            <button type="button" data-action="delete" aria-label="Удалить" tabindex="0">Удалить</button>
                            @foreach ($item['fields'] ?? [] as $fieldId => $field)
                                @php
                                    $origin = $field['origin'] ?? [];
                                    $source = $origin['source'] ?? 'schema';
                                    $locked = (bool) ($origin['locked'] ?? false);
                                    $afterReset = $origin['afterReset']['value'] ?? null;
                                @endphp
                                <div class="cms-editor__field" data-field="{{ $fieldId }}" data-mode="{{ $field['mode'] }}">
                                    <label>{{ $fieldId }}</label>
                                    <span class="cms-editor__value">{{ is_scalar($field['value']) ? (string) $field['value'] : json_encode($field['value']) }}</span>
                                    @if ($locked)
                                        <span class="cms-editor__badge">Задано в коде</span>
                                    @elseif ($source === 'local')
                                        <span class="cms-editor__badge">Только здесь</span>
                                        @if ($afterReset !== null)
                                            <button type="button" data-reset="{{ $fieldId }}" tabindex="0">Сбросить до {{ $afterReset }}</button>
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
@else
    <p role="alert">Доступ ограничен</p>
@endif
</section>
