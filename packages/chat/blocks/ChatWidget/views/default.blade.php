<section class="flexcms-chat-widget" aria-label="{{ $view->heading }}" data-widget-root="chat.widget" data-space-key="{{ $view->spaceKey }}"@if (isset($view->subjectType)) data-subject-type="{{ $view->subjectType }}"@endif @if (isset($view->subjectId)) data-subject-id="{{ $view->subjectId }}"@endif>
    <header class="flexcms-chat-widget__header">
        <h2>{{ $view->heading }}</h2>
        @if (! empty($view->status))
            <span class="flexcms-chat-widget__status">{{ $view->status }}</span>
        @endif
    </header>
    <div class="flexcms-chat-widget__body">
        @if (isset($view->threadId))
            <p class="flexcms-chat-widget__thread" data-chat-thread="{{ $view->threadId }}">{{ $view->threadId }}</p>
        @endif
        @if (! empty($view->messages) && is_array($view->messages))
            <ul class="flexcms-chat-widget__messages" role="log" aria-live="polite">
                @foreach ($view->messages as $msg)
                    <li class="flexcms-chat-widget__message">
                        <strong>{{ $msg['author'] ?? 'Guest' }}</strong>
                        <span>{{ $msg['body'] ?? '' }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</section>
