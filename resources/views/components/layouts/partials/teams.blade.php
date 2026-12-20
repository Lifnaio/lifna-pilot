{{-- Switching team is a POST, so each row is its own small form. The prefix keeps ids apart when the list shows twice. --}}
@foreach ($organisations as $org)
    <form method="POST" action="{{ route('organisations.switch', $org) }}">
        @csrf
        <button type="submit" role="menuitemradio" data-lifna-item tabindex="-1" aria-checked="{{ $org->is($currentOrganisation) ? 'true' : 'false' }}"
            class="group/item flex min-h-9 w-full items-center gap-2.5 rounded-control px-2.5 py-1.5 text-left text-sm text-fg outline-none transition-colors hover:bg-subtle focus:bg-subtle aria-checked:font-medium [@media(pointer:coarse)]:min-h-11">
            <iconify-icon icon="{{ $org->personal ? 'lucide:user-round' : 'lucide:building-2' }}" class="flex-shrink-0 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
            <span class="min-w-0 flex-1 truncate">{{ $org->name }}</span>
            <iconify-icon icon="lucide:check" class="invisible flex-shrink-0 text-base group-aria-checked/item:visible" aria-hidden="true"></iconify-icon>
        </button>
    </form>
@endforeach
<x-lifna::dropdown-separator />
<x-lifna::dropdown-item :href="route('teams.create')" icon="lucide:plus">New team</x-lifna::dropdown-item>
