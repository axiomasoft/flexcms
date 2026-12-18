@foreach ($block['fields'] ?? [] as $fieldId => $field)
    @php
        $inst = $block['instance'];
        $spec = $field['spec'] ?? [];
        $type = $spec['type'] ?? 'text';
        $locked = (bool) ($field['origin']['locked'] ?? false);
        $inputId = 'field-'.$inst.'-'.$fieldId;
        $inputVal = is_scalar($field['value']) ? (string) $field['value'] : json_encode($field['value'], JSON_UNESCAPED_UNICODE);
    @endphp
    <div class="cms-editor__field" data-field="{{ $fieldId }}" data-mode="{{ $field['mode'] }}" data-field-type="{{ $type }}">
        <label for="{{ $inputId }}">{{ $fieldId }}</label>
        @if ($type === 'boolean')
            <input id="{{ $inputId }}" type="checkbox" @checked($field['value']) @disabled($locked) wire:change="setLocalField('{{ $inst }}', '{{ $fieldId }}', $event.target.checked)">
        @elseif ($type === 'choice')
            <select id="{{ $inputId }}" @disabled($locked) wire:change="setLocalField('{{ $inst }}', '{{ $fieldId }}', $event.target.value)">
                @foreach ($spec['values'] ?? [] as $choice)
                    <option value="{{ $choice }}" @selected($field['value'] === $choice)>{{ $choice }}</option>
                @endforeach
            </select>
        @elseif ($type === 'link')
            <input id="{{ $inputId }}" type="text" value="{{ $field['value']['label'] ?? '' }}" aria-label="Текст ссылки" @disabled($locked)
                   wire:change="setLinkField('{{ $inst }}', '{{ $fieldId }}', 'label', $event.target.value)">
            <input type="url" value="{{ $field['value']['href'] ?? '' }}" aria-label="HTTPS адрес" @disabled($locked)
                   wire:change="setLinkField('{{ $inst }}', '{{ $fieldId }}', 'href', $event.target.value)">
        @elseif ($type === 'image-use')
            <button type="button" id="{{ $inputId }}" data-image-picker="{{ $inst }}.{{ $fieldId }}" wire:click="openImagePicker('{{ $inst }}', '{{ $fieldId }}')" @disabled($locked)>Выбрать изображение</button>
            @if (is_array($field['value']))
                <span data-image-ref="{{ $field['value']['fileRef'] }}">{{ $field['value']['alt'] }}</span>
            @endif
        @elseif ($type === 'list')
            <textarea id="{{ $inputId }}" name="fields[{{ $inst }}][{{ $fieldId }}]" data-input="{{ $inst }}.{{ $fieldId }}"
                      @disabled($locked) wire:change="setLocalField('{{ $inst }}', '{{ $fieldId }}', $event.target.value)">{{ $inputVal }}</textarea>
        @else
            <input id="{{ $inputId }}" type="{{ $type === 'integer' ? 'number' : 'text' }}" value="{{ $inputVal }}"
                   name="fields[{{ $inst }}][{{ $fieldId }}]" data-input="{{ $inst }}.{{ $fieldId }}"
                   @if (isset($spec['min'])) min="{{ $spec['min'] }}" @endif
                   @if (isset($spec['max']) && $type === 'integer') max="{{ $spec['max'] }}" @endif
                   @disabled($locked) wire:change="setLocalField('{{ $inst }}', '{{ $fieldId }}', $event.target.value)">
        @endif
        @if ($locked)
            <span class="cms-editor__badge">Задано в коде</span>
        @elseif (($field['origin']['source'] ?? 'schema') === 'local')
            <span class="cms-editor__badge">Только здесь</span>
            <button type="button" wire:click="resetField('{{ $inst }}', '{{ $fieldId }}')" data-reset="{{ $fieldId }}">Сбросить</button>
        @else
            <span class="cms-editor__badge">Из {{ $field['origin']['source'] ?? 'schema' }}</span>
        @endif
    </div>
@endforeach
@foreach ($block['slots'] ?? [] as $childSlot => $children)
    <div data-child-slot="{{ $childSlot }}">
        @foreach ($children as $child)
            @include('content::filament.block-fields', ['block' => $child])
        @endforeach
    </div>
@endforeach
