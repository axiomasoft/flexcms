<section class="fcms-hero">
    <div class="fcms-hero__content">
        @if (! empty($view->eyebrow))
            <p class="fcms-hero__eyebrow">{{ $view->eyebrow }}</p>
        @endif
        <h1 class="fcms-hero__title">{{ $view->heading }}</h1>
        @if (! empty($view->subtitle))
            <p class="fcms-hero__subtitle">{{ $view->subtitle }}</p>
        @endif
        @if (! empty($view->ctaLabel) && ! empty($view->ctaHref))
            <p class="fcms-hero__actions">
                <a class="fcms-button fcms-button--primary" href="{{ $view->ctaHref }}">{{ $view->ctaLabel }}</a>
            </p>
        @endif
    </div>
    @if (! empty($view->image) && is_object($view->image) && (! empty($view->image->url) || ! empty($view->image->src)))
        <figure class="fcms-hero__media">
            <img src="{{ $view->image->url ?? $view->image->src }}" alt="{{ $view->image->alt ?? '' }}"
                 @if (! empty($view->image->width)) width="{{ $view->image->width }}"@endif
                 @if (! empty($view->image->height)) height="{{ $view->image->height }}"@endif
                 @if (! empty($view->image->srcset)) srcset="{{ $view->image->srcset }}" sizes="{{ $view->image->sizes ?? '100vw' }}"@endif
                 @if (isset($view->image->focalX, $view->image->focalY) && is_numeric($view->image->focalX) && is_numeric($view->image->focalY)) style="object-position: {{ (float) $view->image->focalX }}% {{ (float) $view->image->focalY }}%;"@endif
                 loading="eager" fetchpriority="high" decoding="async">
        </figure>
    @endif
</section>
