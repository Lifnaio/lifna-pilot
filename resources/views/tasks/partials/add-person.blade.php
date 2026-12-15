{{-- Beside Send, so bringing a teammate in doesn't mean leaving the chat. Each person submits a form
     outside the message form (forms can't nest), so it works without JavaScript too. --}}
<details class="relative" data-add-person>
    <summary class="flex cursor-pointer list-none items-center gap-1.5 rounded-lg px-2.5 py-1.5 text-sm font-medium text-slate-600 hover:bg-slate-100 hover:text-purple-700 [&::-webkit-details-marker]:hidden" title="Bring a teammate into this task">
        <iconify-icon icon="lucide:user-plus"></iconify-icon>
        <span>Add person</span>
    </summary>
    <div class="absolute bottom-full right-0 z-20 mb-2 w-72 rounded-xl bg-white p-2 shadow-xl ring-1 ring-slate-200">
        <p class="px-2 pb-1 pt-1 text-xs font-medium text-slate-500">Work on this task with</p>
        @if ($shareCandidates->count() > 6)
            <label for="add-person-search" class="sr-only">Find a teammate</label>
            <input id="add-person-search" type="search" placeholder="Find a teammate…" autocomplete="off" data-add-person-search
                class="mb-1 block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
        @endif
        <ul class="max-h-64 overflow-y-auto">
            @foreach ($shareCandidates as $candidate)
                <li data-add-person-option="{{ mb_strtolower($candidate->name.' '.$candidate->email) }}">
                    <button type="submit" form="add-person-{{ $candidate->id }}" class="flex w-full items-center gap-2 rounded-lg px-2 py-1.5 text-left text-sm hover:bg-purple-50 focus:bg-purple-50 focus:outline-none">
                        <span class="flex h-7 w-7 flex-shrink-0 items-center justify-center rounded-full bg-slate-100 text-xs font-semibold text-slate-700" aria-hidden="true">{{ mb_strtoupper(mb_substr($candidate->name, 0, 1)) }}</span>
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-slate-800">{{ $candidate->name }}</span>
                            <span class="block text-xs text-slate-500">{{ $candidate->membership->role->label() }}</span>
                        </span>
                        <iconify-icon icon="lucide:plus" class="text-slate-400"></iconify-icon>
                    </button>
                </li>
            @endforeach
        </ul>
        <p class="hidden px-2 py-2 text-sm text-slate-500" data-add-person-none>Nobody by that name.</p>
        <p class="border-t border-slate-100 px-2 pt-2 text-xs text-slate-500">They get an email and can chat and answer questions here.</p>
    </div>
</details>
