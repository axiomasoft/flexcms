@if (isset($view->link['href']) && $view->link['href'] !== '')
<a href="{{ $view->link['href'] }}">{{ $view->link['label'] }}</a>
@else
<span @if (isset($view->link['nodeId']) || isset($view->link['targetNodeId'])) data-target-node="{{ $view->link['nodeId'] ?? $view->link['targetNodeId'] }}" @endif>{{ $view->link['label'] }}</span>
@endif
