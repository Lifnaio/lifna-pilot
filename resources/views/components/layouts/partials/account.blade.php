{{-- The account menu, with the theme switch in it, at the foot of every sidebar. --}}
<section aria-label="Account" class="flex items-center gap-2 border-t border-line px-3 py-2.5" data-sidebar-account>
    <x-lifna::dropdown id="account-menu" width="lg" class="min-w-0 flex-1 [&_[role=menu]]:max-h-[calc(100dvh-5rem)]">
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
        {{-- lifna-ui's theme-toggle holds plain buttons, which a menu's arrow keys skip, so these are menu items (theme-menu.js). --}}
        <div role="group" aria-label="Theme" class="flex items-center justify-between gap-3 py-1 pl-2.5 pr-1 text-sm text-fg" data-theme-menu>
            <span aria-hidden="true">Theme</span>
            <span class="inline-flex items-center gap-px rounded-control border border-line bg-subtle p-0.5" role="none">
                @foreach (['light' => ['lucide:sun', 'Light'], 'dark' => ['lucide:moon', 'Dark'], 'system' => ['lucide:monitor', 'System']] as $mode => [$icon, $label])
                    <button type="button" role="menuitemradio" tabindex="-1" data-theme-option="{{ $mode }}" title="{{ $label }}" aria-label="{{ $label }} theme" aria-checked="false"
                        class="flex h-7 w-8 items-center justify-center rounded-[4px] text-fg-muted transition-colors hover:text-fg focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent aria-checked:bg-surface aria-checked:text-fg aria-checked:shadow-surface forced-colors:aria-checked:outline forced-colors:aria-checked:outline-1 [@media(pointer:coarse)]:h-10 [@media(pointer:coarse)]:w-11">
                        <iconify-icon icon="{{ $icon }}" class="text-sm" aria-hidden="true"></iconify-icon>
                    </button>
                @endforeach
            </span>
        </div>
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
</section>
