<nav class="fcms-breadcrumbs" aria-label="Breadcrumb">
    <ol>
        @foreach (($view->items ?? []) as $item)
            <li>
                @if (! empty($item['href']))
                    <a href="{{ $item['href'] }}">{{ $item['label'] ?? '' }}</a>
                @else
                    <span aria-current="page">{{ $item['label'] ?? '' }}</span>
                @endif
            </li>
        @endforeach
    </ol>
</nav>
