{{-- The version travels with the form, so what is recorded is what this person was shown. --}}
@if (\App\Services\Legal\Terms::required())
    <input type="hidden" name="terms_version" value="{{ \App\Services\Legal\Terms::version() }}">
    <p class="text-center text-xs leading-5 text-fg-muted">By creating an account you accept the <x-lifna::link :href="route('terms')" :subtle="true" target="_blank">terms of service</x-lifna::link> and have read the <x-lifna::link :href="route('privacy')" :subtle="true" target="_blank">privacy notice</x-lifna::link>.</p>
@else
    <p class="text-center text-xs leading-5 text-fg-muted">By creating an account you have read the <x-lifna::link :href="route('privacy')" :subtle="true">privacy notice</x-lifna::link>.</p>
@endif
