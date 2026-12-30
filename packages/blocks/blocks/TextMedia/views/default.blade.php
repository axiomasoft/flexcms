<section class="text-media">
    <h2>{{ $view->heading }}</h2>
    <p>{{ $view->text }}</p>
    @if ($view->image !== null)
        <img src="{{ $view->image->src }}" alt="{{ $view->image->alt }}"
             width="{{ $view->image->width }}" height="{{ $view->image->height }}"
             @if (! empty($view->image->srcset)) srcset="{{ $view->image->srcset }}" sizes="{{ $view->image->sizes ?? '(min-width: 768px) 50vw, 100vw' }}"@endif
             @if (isset($view->image->focalX, $view->image->focalY) && is_numeric($view->image->focalX) && is_numeric($view->image->focalY)) style="object-position: {{ (float) $view->image->focalX }}% {{ (float) $view->image->focalY }}%;"@endif
             loading="lazy" decoding="async">
    @endif
</section>
