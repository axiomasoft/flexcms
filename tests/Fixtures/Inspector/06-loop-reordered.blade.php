<ul class="pickup__list">
    @foreach($items as $point)
        <li class="pickup__row"
            data-click="row.{{ $point['id'] }}"
            @if($preview) data-flex-ref="{{ $refs['row.' . $point['id']] }}" data-flex-item-key="{{ $point['id'] }}" @endif>
            <span>{{ $point['address'] }}</span>
            <strong>{{ $point['title'] }}</strong>
        </li>
    @endforeach
</ul>
