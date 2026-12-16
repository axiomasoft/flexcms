<div class="clone-stack">
    <section class="pickup" @if($preview) data-flex-ref="{{ $refs['front-7.limit'] }}" @endif>
        <h3>Original</h3>
    </section>
    <section class="pickup" @if($preview) data-flex-ref="{{ $refs['front-8.limit'] }}" @endif>
        <h3 data-click="card.heading">Cloned</h3>
    </section>
</div>
