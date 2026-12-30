<section class="fcms-contact-form" aria-label="{{ $view->heading }}">
    <h2>{{ $view->heading }}</h2>
    @if (isset($view->action))
        <form method="post" action="{{ $view->action }}">
            <input type="hidden" name="_token" value="{{ $view->csrf }}">
            <input type="text" name="_hp" value="" tabindex="-1" autocomplete="off" aria-hidden="true" hidden>
            <label>Message <textarea name="text" maxlength="4000" required></textarea></label>
            <label>Email <input name="reply" type="email" maxlength="254" placeholder="you@example.com" required></label>
            <button type="submit">Send message</button>
        </form>
    @else
        <p>Contact form is available on the published page.</p>
    @endif
</section>
