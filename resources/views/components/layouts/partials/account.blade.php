{{-- The account menu and theme switch at the foot of both sidebars, tasks and settings. --}}
<section aria-label="Account and theme" class="flex items-center gap-2 border-t border-line px-3 py-2.5" data-sidebar-account>
    <x-lifna::dropdown id="account-menu" width="lg" class="min-w-0 flex-1">
        <x-slot:trigger>
            <button type="button" id="account-menu-button" data-lifna-menu-button aria-haspopup="menu" aria-expanded="false" aria-controls="account-menu-menu"
                class="flex min-h-9 w-full min-w-0 items-center gap-2 rounded-control px-1.5 text-left transition-colors hover:bg-subtle">
                <x-avatar :user="$me" class="h-6 w-6 rounded-full bg-subtle text-2xs font-semibold text-fg-muted" aria-hidden="true" />
                <span data-sidebar-label class="min-w-0 flex-1 truncate text-sm font-medium text-fg"><span class="sr-only">Account: </span>{{ $me->name }}</span>
                <iconify-icon icon="lucide:chevrons-up-down" data-sidebar-hide class="flex-shrink-0 text-sm text-fg-muted" aria-hidden="true"></iconify-icon>
            </button>
        </x-slot:trigger>
        <x-slot:header>
            <p class="truncate px-2.5 pt-1.5 text-sm font-medium text-fg">{{ $me->name }}</p>
            <p class="truncate px-2.5 pb-1.5 text-xs text-fg-muted">{{ $me->email }}</p>
        </x-slot:header>
        <x-lifna::dropdown-item :href="route('settings.account')" icon="lucide:user-round">Your account</x-lifna::dropdown-item>
        @if ($me->isSuperAdmin())
            <x-lifna::dropdown-item :href="route('admin.overview')" icon="lucide:shield-check" data-super-admin-entry>Super admin</x-lifna::dropdown-item>
        @endif
        <x-lifna::dropdown-item :href="route('help.index')" icon="lucide:life-buoy">Help</x-lifna::dropdown-item>
        <x-lifna::dropdown-item :href="route('whats-new')" icon="lucide:megaphone">What's new</x-lifna::dropdown-item>
        <x-lifna::dropdown-item :href="route('privacy')" icon="lucide:shield">Privacy</x-lifna::dropdown-item>
        @if ($currentOrganisation)
            <x-lifna::dropdown-separator />
            <p class="px-2.5 pb-1 pt-1.5 text-xs font-medium text-fg-muted">Team</p>
            @include('components.layouts.partials.teams', ['prefix' => 'account'])
        @endif
        <x-lifna::dropdown-separator />
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit" role="menuitem" data-lifna-item tabindex="-1" class="flex min-h-9 w-full items-center gap-2.5 rounded-control px-2.5 py-1.5 text-left text-sm text-danger-fg outline-none transition-colors hover:bg-danger-soft focus:bg-danger-soft [@media(pointer:coarse)]:min-h-11">
                <iconify-icon icon="lucide:log-out" class="text-base" aria-hidden="true"></iconify-icon> Sign out
            </button>
        </form>
        @if ($release = app(\App\Services\Feedback\CurrentRelease::class)->keptTag())
            <x-slot:footer>
                <p class="px-2.5 py-1 text-xs text-fg-muted">Pilot {{ $release }}</p>
            </x-slot:footer>
        @endif
    </x-lifna::dropdown>
    <x-lifna::theme-toggle data-sidebar-hide />
</section>
