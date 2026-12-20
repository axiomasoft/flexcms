<a @if (isset($view->link['href'])) href="{{ $view->link['href'] }}" @else data-target-node="{{ $view->link['nodeId'] ?? $view->link['targetNodeId'] }}" @endif>{{ $view->link['label'] }}</a>
