<figure class="content-image">
    @if (is_object($view->image ?? null))
        <img src="{{ $view->image->src }}" alt="{{ $view->image->alt }}"
             width="{{ $view->image->width }}" height="{{ $view->image->height }}"
             @if (! empty($view->image->srcset)) srcset="{{ $view->image->srcset }}" sizes="{{ $view->image->sizes ?? '100vw' }}"@endif
             @if (isset($view->image->focalX, $view->image->focalY) && is_numeric($view->image->focalX) && is_numeric($view->image->focalY)) style="object-position: {{ (float) $view->image->focalX }}% {{ (float) $view->image->focalY }}%;"@endif
             loading="lazy" decoding="async">
    @elseif (is_array($view->image ?? null))
        {{-- The admitted draft preview shows a reference, never unverified bytes. --}}
        <span data-image-ref="{{ $view->image['fileRef'] }}">{{ $view->image['alt'] }}</span>
    @endif
</figure>
