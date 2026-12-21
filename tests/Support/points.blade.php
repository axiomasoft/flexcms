@foreach ($points->items as $point)
<article data-id="{{ $point['id'] }}"><h3>{{ $point['title'] }}</h3><address>{{ $point['address'] }}</address></article>
@endforeach
