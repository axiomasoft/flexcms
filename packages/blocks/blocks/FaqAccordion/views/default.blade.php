<section class="fcms-faq">
    @if (! empty($view->heading))
        <h2>{{ $view->heading }}</h2>
    @endif
    @foreach (($view->items ?? []) as $item)
        <details class="fcms-faq__item">
            <summary>{{ $item['question'] ?? '' }}</summary>
            <p>{{ $item['answer'] ?? '' }}</p>
        </details>
    @endforeach
</section>
