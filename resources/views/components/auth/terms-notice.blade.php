{{-- Plain links, because lifna-ui's leaves a space before the full stop. --}}
{{-- The version travels with the form, so what is recorded is what this person was shown. --}}
@if (\App\Services\Legal\Terms::required())
    <input type="hidden" name="terms_version" value="{{ \App\Services\Legal\Terms::version() }}">
    <p class="text-center text-xs leading-5 text-fg-muted">By creating an account you accept the <a href="{{ route('terms') }}" target="_blank" rel="noopener" class="font-medium text-fg underline underline-offset-2">terms of service</a> and have read the <a href="{{ route('privacy') }}" target="_blank" rel="noopener" class="font-medium text-fg underline underline-offset-2">privacy notice</a>.</p>
@else
    <p class="text-center text-xs leading-5 text-fg-muted">By creating an account you have read the <a href="{{ route('privacy') }}" class="font-medium text-fg underline underline-offset-2">privacy notice</a>.</p>
@endif
