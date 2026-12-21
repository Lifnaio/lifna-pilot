{{-- Beside Send, so bringing a teammate in doesn't mean leaving the chat. Each person submits a form
     outside the message form (forms can't nest), so it works without JavaScript too. --}}
<details class="relative" data-add-person>
    <summary class="flex h-8 w-8 cursor-pointer list-none items-center justify-center rounded-control text-fg-muted hover:bg-subtle hover:text-fg [&::-webkit-details-marker]:hidden" title="Add a teammate to this task">
        <iconify-icon icon="lucide:user-plus" class="text-lg" aria-hidden="true"></iconify-icon>
        <span class="sr-only">Add person</span>
    </summary>
    <div class="absolute bottom-full right-0 z-20 mb-2 w-72 rounded-card bg-surface p-2 shadow-overlay ring-1 ring-line">
        <p class="px-2 pb-1 pt-1 text-xs font-medium text-fg-muted">Work on this task with</p>
        @if ($shareCandidates->count() > 6)
            <label for="add-person-search" class="sr-only">Find a teammate</label>
            <input id="add-person-search" type="search" placeholder="Find a teammate…" autocomplete="off" data-add-person-search
                class="mb-1 block w-full rounded-control border-line-control text-sm shadow-surface focus:border-accent focus:ring-accent">
        @endif
        <ul class="max-h-64 overflow-y-auto">
            @foreach ($shareCandidates as $candidate)
                <li data-add-person-option="{{ mb_strtolower($candidate->name.' '.$candidate->email) }}">
                    <button type="submit" form="add-person-{{ $candidate->id }}" class="flex w-full items-center gap-2 rounded-control px-2 py-1.5 text-left text-sm hover:bg-subtle focus:bg-accent-soft focus:outline-none">
                        <x-avatar :user="$candidate" class="h-7 w-7 rounded-full bg-subtle text-xs font-semibold text-fg-muted" aria-hidden="true" />
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-fg">{{ $candidate->name }}</span>
                            <span class="block text-xs text-fg-muted">{{ $candidate->membership->role->label() }}{{ ($restrictedCandidates ?? collect())->contains($candidate->id) ? ' · No access to every repository' : '' }}</span>
                        </span>
                        <iconify-icon icon="lucide:plus" class="text-fg-subtle"></iconify-icon>
                    </button>
                </li>
            @endforeach
        </ul>
        <p class="hidden px-2 py-2 text-sm text-fg-muted" data-add-person-none>Nobody by that name.</p>
        <p class="border-t border-line px-2 pt-2 text-xs text-fg-muted">They get an email and can chat and answer questions here.{{ ($restrictedCandidates ?? collect())->isNotEmpty() ? ' Anyone without access to every repository sees only that you invited them until GitHub gives them access.' : '' }}</p>
    </div>
</details>
