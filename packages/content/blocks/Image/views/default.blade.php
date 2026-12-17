<figure class="content-image">
    @if (($view->image ?? null) !== null)
        <span data-image-ref="{{ $view->image['fileRef'] }}">{{ $view->image['alt'] }}</span>
    @endif
</figure>
