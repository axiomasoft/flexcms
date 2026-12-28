<section class="flexcms-chat-widget" aria-label="{{ $view->heading }}" data-widget-root="chat.widget" data-space-key="{{ $view->spaceKey }}"@if (isset($view->subjectType)) data-subject-type="{{ $view->subjectType }}"@endif @if (isset($view->subjectId)) data-subject-id="{{ $view->subjectId }}"@endif>
    <h2>{{ $view->heading }}</h2>
    @if (isset($view->threadId))
        <p data-chat-thread="{{ $view->threadId }}">{{ $view->threadId }}</p>
    @endif
</section>
