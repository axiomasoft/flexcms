<section class="conditional-wrap">
    @if($visible)
        <div @if($preview) data-flex-ref="{{ $refs['front-7.limit'] }}" @endif data-click="missing">Hidden</div>
    @endif
</section>
