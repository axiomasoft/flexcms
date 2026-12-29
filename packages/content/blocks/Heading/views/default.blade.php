@if (($view->level ?? 'h2') === 'h1')
<h1>{{ $view->heading }}</h1>
@elseif (($view->level ?? 'h2') === 'h3')
<h3>{{ $view->heading }}</h3>
@elseif (($view->level ?? 'h2') === 'h4')
<h4>{{ $view->heading }}</h4>
@elseif (($view->level ?? 'h2') === 'h5')
<h5>{{ $view->heading }}</h5>
@elseif (($view->level ?? 'h2') === 'h6')
<h6>{{ $view->heading }}</h6>
@else
<h2>{{ $view->heading }}</h2>
@endif
