@php
    $updated = \Illuminate\Support\Carbon::parse(config('pilot.terms.version'))->format('j F Y');
    $contact = config('pilot.privacy.terms_email') ?: config('pilot.privacy.contact');
@endphp
<x-layouts.auth title="Terms of service" :heading="$acceptedBefore ? 'Our terms have changed' : 'Please accept our terms'" :subtitle="'Last updated '.$updated">
    <div class="space-y-4 text-sm text-fg-muted">
        @if (session('error'))
            <x-lifna::alert tone="danger" :live="false">{{ session('error') }}</x-lifna::alert>
        @endif
        <p>Read the <x-lifna::link :href="route('terms')" target="_blank">terms of service</x-lifna::link> and accept them to carry on using Pilot. We record the version you accepted and when.</p>
        <form method="POST" action="{{ route('terms.accept.store') }}" data-busy-on-submit>
            @csrf
            <input type="hidden" name="terms_version" value="{{ config('pilot.terms.version') }}">
            <x-lifna::button class="w-full !h-10">Accept and continue</x-lifna::button>
        </form>
        <p>
            Your work stays as it is until you decide.
            @if ($contact)
                Questions go to <x-lifna::link :href="'mailto:'.$contact">{{ $contact }}</x-lifna::link>.
            @endif
        </p>
    </div>
    <x-slot:after>
        Don't want to accept?
        <form method="POST" action="{{ route('logout') }}" class="inline">@csrf<button type="submit" class="font-medium text-accent-fg underline underline-offset-2 hover:text-fg">Sign out</button></form>
    </x-slot:after>
</x-layouts.auth>
