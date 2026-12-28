{{--
    The super admin area takes the task sidebar's place, as Settings does (Cloud's contextual navigation): Back to
    tasks, then the platform sections. Below 64em the same element is the menu drawer. Every page still checks the
    super admin role and a recent password on the server; this list only decides what is shown.
--}}
@php
    $navigation = app(\App\Services\Navigation\SettingsNavigation::class);
    $sections = [
        'Platform' => [
            ['overview', 'Overview', 'lucide:layout-dashboard', route('admin.overview')],
            ['teams', 'Teams', 'lucide:building-2', route('admin.teams')],
            ['workspaces', 'Personal workspaces', 'lucide:circle-user-round', route('admin.teams', ['show' => 'personal'])],
            ['people', 'People', 'lucide:users', route('admin.users')],
        ],
        ...(app(\App\Services\Feedback\PilotRepository::class)->isConfigured() ? ['Feedback' => [
            ['feature-requests', 'Feature requests', 'lucide:lightbulb', route('admin.feature-requests'), \App\Models\FeatureRequest::where('status', \App\Models\FeatureRequest::PENDING)->count()],
        ]] : []),
        'Money' => [
            ['usage', 'AI usage', 'lucide:chart-column', route('admin.usage')],
            ['billing', 'Billing', 'lucide:receipt', route('admin.billing')],
        ],
    ];
@endphp
<x-lifna::app-sidebar id="sidebar" label="Super admin" width="lg" data-admin-sidebar>
    <x-slot:header>
        <nav aria-label="Leave super admin" class="contents">
            <x-lifna::nav-item :href="$navigation->tasksUrl(request())" icon="lucide:arrow-left" data-back-to-tasks>{{ $currentOrganisation ? 'Back to tasks' : 'Back to Pilot' }}</x-lifna::nav-item>
        </nav>
    </x-slot:header>

    <h2 class="px-2.5 pb-1 pt-1 text-sm font-semibold text-fg max-lg:sr-only">Super admin</h2>
    <p class="px-2.5 pb-2 text-xs text-fg-muted max-lg:sr-only">Every team on this installation</p>
    @foreach ($sections as $title => $items)
        <x-lifna::nav-section :title="$title" data-admin-group="{{ \Illuminate\Support\Str::slug($title) }}">
            @foreach ($items as $item)
                @php([$key, $label, $icon, $url] = $item)
                @php($waiting = $item[4] ?? 0)
                <x-lifna::nav-item :href="$url" :icon="$icon" :active="$current === $key" :count="$waiting ?: null" :count-label="$waiting ? $waiting.' waiting' : null" data-admin-link="{{ $key }}">{{ $label }}</x-lifna::nav-item>
            @endforeach
        </x-lifna::nav-section>
    @endforeach

    <x-slot:footer class="!block !p-0">
        @include('components.layouts.partials.account')
    </x-slot:footer>
</x-lifna::app-sidebar>
