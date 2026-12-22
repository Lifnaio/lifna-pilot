{{-- The "Use saved filters" switch and what it does. Needs $savedLinks, $statusNames (id => name) and $on. --}}
@if ($savedLinks->isNotEmpty())
    <label class="mb-2 inline-flex items-center gap-2 text-sm text-fg-muted" data-saved-filters>
        <input type="hidden" name="use_saved" value="0">
        <input type="checkbox" name="use_saved" value="1" @checked($on) class="mt-0.5 h-4 w-4 flex-shrink-0 rounded-[4px] border-line-control bg-surface text-accent transition-colors focus:ring-2 focus:ring-accent/25 focus:ring-offset-0">
        <span>
            Use saved filters
            <span class="text-fg-muted">({{ $savedLinks->map(function ($link) use ($statusNames) {
                $hidden = collect($link->hiddenStatusIds())->map(fn ($id) => $statusNames[$id] ?? null);
                $parts = array_filter([
                    $link->filter_label ? 'labelled '.$link->filter_label : null,
                    $hidden->isEmpty() ? null : ($hidden->filter()->count() === $hidden->count() ? 'hiding '.$hidden->implode(', ') : 'hiding '.$hidden->count().' '.\Illuminate\Support\Str::plural('status', $hidden->count())),
                ]);

                return $link->jira_project_key.': '.implode(', ', $parts);
            })->implode('; ') }})</span>
        </span>
    </label>
@endif
