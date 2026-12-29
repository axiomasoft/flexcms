<div class="fcms-richtext">
@if (! empty($view->nodes) && is_array($view->nodes))
    @foreach ($view->nodes as $node)
        @if (($node['type'] ?? '') === 'heading')
            @if (($node['level'] ?? 2) === 1)
                <h1>@foreach (($node['inlines'] ?? []) as $inline)@if (($inline['type'] ?? '') === 'strong')<strong>{{ $inline['text'] }}</strong>@elseif (($inline['type'] ?? '') === 'em')<em>{{ $inline['text'] }}</em>@elseif (($inline['type'] ?? '') === 'code')<code>{{ $inline['text'] }}</code>@elseif (($inline['type'] ?? '') === 'link' && ! empty($inline['href']))<a href="{{ $inline['href'] }}" rel="noopener noreferrer">{{ $inline['text'] }}</a>@else{{ $inline['text'] ?? '' }}@endif @endforeach</h1>
            @elseif (($node['level'] ?? 2) === 3)
                <h3>@foreach (($node['inlines'] ?? []) as $inline)@if (($inline['type'] ?? '') === 'strong')<strong>{{ $inline['text'] }}</strong>@elseif (($inline['type'] ?? '') === 'em')<em>{{ $inline['text'] }}</em>@elseif (($inline['type'] ?? '') === 'code')<code>{{ $inline['text'] }}</code>@elseif (($inline['type'] ?? '') === 'link' && ! empty($inline['href']))<a href="{{ $inline['href'] }}" rel="noopener noreferrer">{{ $inline['text'] }}</a>@else{{ $inline['text'] ?? '' }}@endif @endforeach</h3>
            @else
                <h2>@foreach (($node['inlines'] ?? []) as $inline)@if (($inline['type'] ?? '') === 'strong')<strong>{{ $inline['text'] }}</strong>@elseif (($inline['type'] ?? '') === 'em')<em>{{ $inline['text'] }}</em>@elseif (($inline['type'] ?? '') === 'code')<code>{{ $inline['text'] }}</code>@elseif (($inline['type'] ?? '') === 'link' && ! empty($inline['href']))<a href="{{ $inline['href'] }}" rel="noopener noreferrer">{{ $inline['text'] }}</a>@else{{ $inline['text'] ?? '' }}@endif @endforeach</h2>
            @endif
        @elseif (($node['type'] ?? '') === 'blockquote')
            <blockquote>@foreach (($node['inlines'] ?? []) as $inline)@if (($inline['type'] ?? '') === 'strong')<strong>{{ $inline['text'] }}</strong>@elseif (($inline['type'] ?? '') === 'em')<em>{{ $inline['text'] }}</em>@elseif (($inline['type'] ?? '') === 'code')<code>{{ $inline['text'] }}</code>@elseif (($inline['type'] ?? '') === 'link' && ! empty($inline['href']))<a href="{{ $inline['href'] }}" rel="noopener noreferrer">{{ $inline['text'] }}</a>@else{{ $inline['text'] ?? '' }}@endif @endforeach</blockquote>
        @elseif (($node['type'] ?? '') === 'ul')
            <ul>@foreach (($node['items'] ?? []) as $item)<li>@foreach ($item as $inline)@if (($inline['type'] ?? '') === 'strong')<strong>{{ $inline['text'] }}</strong>@elseif (($inline['type'] ?? '') === 'em')<em>{{ $inline['text'] }}</em>@elseif (($inline['type'] ?? '') === 'code')<code>{{ $inline['text'] }}</code>@elseif (($inline['type'] ?? '') === 'link' && ! empty($inline['href']))<a href="{{ $inline['href'] }}" rel="noopener noreferrer">{{ $inline['text'] }}</a>@else{{ $inline['text'] ?? '' }}@endif @endforeach</li>@endforeach</ul>
        @elseif (($node['type'] ?? '') === 'ol')
            <ol>@foreach (($node['items'] ?? []) as $item)<li>@foreach ($item as $inline)@if (($inline['type'] ?? '') === 'strong')<strong>{{ $inline['text'] }}</strong>@elseif (($inline['type'] ?? '') === 'em')<em>{{ $inline['text'] }}</em>@elseif (($inline['type'] ?? '') === 'code')<code>{{ $inline['text'] }}</code>@elseif (($inline['type'] ?? '') === 'link' && ! empty($inline['href']))<a href="{{ $inline['href'] }}" rel="noopener noreferrer">{{ $inline['text'] }}</a>@else{{ $inline['text'] ?? '' }}@endif @endforeach</li>@endforeach</ol>
        @else
            <p>@foreach (($node['inlines'] ?? []) as $inline)@if (($inline['type'] ?? '') === 'strong')<strong>{{ $inline['text'] }}</strong>@elseif (($inline['type'] ?? '') === 'em')<em>{{ $inline['text'] }}</em>@elseif (($inline['type'] ?? '') === 'code')<code>{{ $inline['text'] }}</code>@elseif (($inline['type'] ?? '') === 'link' && ! empty($inline['href']))<a href="{{ $inline['href'] }}" rel="noopener noreferrer">{{ $inline['text'] }}</a>@else{{ $inline['text'] ?? '' }}@endif @endforeach</p>
        @endif
    @endforeach
@else
    <p>{{ $view->markdown }}</p>
@endif
</div>
