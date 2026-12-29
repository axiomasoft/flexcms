<div class="content-group">
    <div class="content-group__label">{{ $view->label }}</div>
    @if (!empty($view->slots))
        @foreach ($view->slots as $slotName => $slotContent)
            <div class="content-group__slot" data-slot="{{ $slotName }}">
                @if (is_array($slotContent))
                    @foreach ($slotContent as $child)
                        {{ $child }}
                    @endforeach
                @else
                    {{ $slotContent }}
                @endif
            </div>
        @endforeach
    @endif
</div>
