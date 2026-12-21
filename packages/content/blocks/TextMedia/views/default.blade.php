<section class="text-media">
    <h2>{{ $view->heading }}</h2>
    <p>{{ $view->text }}</p>
    @if ($view->image !== null)
        <img src="{{ $view->image->src }}" alt="{{ $view->image->alt }}"
             width="{{ $view->image->width }}" height="{{ $view->image->height }}">
    @endif
</section>
