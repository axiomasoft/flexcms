<div>
    @if ($editable)
        <form wire:submit="save($refs.title.value)">
            <label>Заголовок <input x-ref="title" value="{{ $title }}" required maxlength="255"></label>
            <button>Сохранить</button>
        </form>
    @else
        <p>{{ $title }}</p>
    @endif
</div>
