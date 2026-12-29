<section class="fcms-cta">
    <div class="fcms-cta__copy">
        <h2>{{ $view->heading }}</h2>
        @if (! empty($view->text))
            <p>{{ $view->text }}</p>
        @endif
    </div>
    <a class="fcms-button fcms-button--primary" href="{{ $view->buttonHref }}">{{ $view->buttonLabel }}</a>
</section>
