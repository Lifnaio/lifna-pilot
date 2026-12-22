{{--
    The settings sidebar takes the task sidebar's place on settings pages (the contextual navigation Cloud
    uses): Back to tasks, then Personal, then the current team and its pages. Below 64em the same element
    is the one menu drawer. The list comes from SettingsNavigation, which the phone index also reads.
    It is as wide as the task sidebar, so the page doesn't jump when switching between the two.
--}}
@php
    $navigation = app(\App\Services\Navigation\SettingsNavigation::class);
    $groups = $navigation->groups($me, $currentOrganisation);
    $initials = $currentOrganisation
        ? strtoupper(collect(preg_split('/[\s\-_]+/', trim($currentOrganisation->name)))->filter()->take(2)->map(fn ($w) => mb_substr($w, 0, 1))->join(''))
        : null;
    $role = $currentOrganisation?->roleOf($me);
@endphp
<x-lifna::app-sidebar id="sidebar" label="Settings" width="lg" data-settings-sidebar>
    <x-slot:header>
        {{-- A landmark of its own, as the task sidebar's tools are, so screen reader users can jump straight back. --}}
        <nav aria-label="Leave settings" class="contents">
            <x-lifna::nav-item :href="$navigation->tasksUrl(request())" icon="lucide:arrow-left" data-back-to-tasks>{{ $currentOrganisation ? 'Back to tasks' : 'Back to Pilot' }}</x-lifna::nav-item>
        </nav>
    </x-slot:header>

    {{-- Inside the navigation landmark (app-sidebar's own title sits outside it); the phone drawer's bar already says Settings. --}}
    <h2 class="px-2.5 pb-1 pt-1 text-sm font-semibold text-fg max-lg:sr-only">Settings</h2>
    <x-lifna::nav-section title="Personal" data-settings-group="personal">
        @foreach ($groups['personal'] as $item)
            <x-lifna::nav-item :href="$item['url']" :icon="$item['icon']" :active="$current === $item['key']" data-settings-link="{{ $item['key'] }}">{{ $item['label'] }}</x-lifna::nav-item>
        @endforeach
    </x-lifna::nav-section>

    @if ($currentOrganisation && $groups['team'])
        <div data-nav-section role="group" aria-labelledby="settings-team-heading" class="space-y-px" data-settings-group="team">
            <p id="settings-team-heading" class="px-2.5 pb-1.5 pt-5 text-xs font-medium text-fg-muted">Team<span class="sr-only">: {{ $currentOrganisation->name }}@if ($role), your role {{ $role->label() }}@endif</span></p>
            {{-- Which team these pages change, before any of them: settings here apply to everyone in it. --}}
            <div class="mb-1.5 flex items-center gap-2.5 rounded-control border border-line bg-surface px-2.5 py-2" data-settings-team-identity aria-hidden="true">
                <span class="flex h-7 w-7 flex-shrink-0 items-center justify-center rounded-[5px] bg-fg text-2xs font-semibold text-fg-inverse">{{ $initials }}</span>
                <span class="min-w-0">
                    <span class="block text-sm font-medium leading-5 text-fg [overflow-wrap:anywhere]">{{ $currentOrganisation->name }}</span>
                    @if ($role)
                        <span class="block text-xs text-fg-muted">{{ $currentOrganisation->personal ? 'Personal team' : 'Your role: '.$role->label() }}</span>
                    @endif
                </span>
            </div>
            @foreach ($groups['team'] as $item)
                <x-lifna::nav-item :href="$item['url']" :icon="$item['icon']" :active="$current === $item['key']" data-settings-link="{{ $item['key'] }}">{{ $item['label'] }}</x-lifna::nav-item>
            @endforeach
        </div>
    @endif

    <x-slot:footer class="!block !p-0">
        @include('components.layouts.partials.account')
    </x-slot:footer>
</x-lifna::app-sidebar>
