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
    @if (! empty($view->image) && is_object($view->image) && ! empty($view->image->url))
        <figure class="fcms-hero__media">
            <img src="{{ $view->image->url }}" alt="{{ $view->image->alt ?? '' }}" loading="eager">
        </figure>
    @endif
</section>
