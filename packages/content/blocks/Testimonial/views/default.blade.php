<figure class="fcms-testimonial">
    <blockquote class="fcms-testimonial__quote">{{ $view->quote }}</blockquote>
    <figcaption class="fcms-testimonial__author">
        <span>{{ $view->author }}</span>
        @if (! empty($view->role))
            <span class="fcms-testimonial__role">{{ $view->role }}</span>
        @endif
    </figcaption>
</figure>
