{{-- Always there, so the poller can fill or empty it as the task moves on. The conversation also opens here (task-workspace.js). --}}
<div id="task-next-action" @class(['flex-shrink-0', 'hidden' => ! $nextAction]) data-next-action>
    @if ($nextAction)
        <x-lifna::button size="sm" variant="secondary" :href="$nextAction['href']" class="max-lg:min-h-10" :target="$nextAction['external'] ? '_blank' : null" :rel="$nextAction['external'] ? 'noopener noreferrer' : null">
            {{ $nextAction['label'] }}
            <iconify-icon icon="{{ $nextAction['external'] ? 'lucide:external-link' : 'lucide:arrow-down' }}" aria-hidden="true"></iconify-icon>
            @if ($nextAction['external'])<span class="sr-only">(opens in a new tab)</span>@endif
        </x-lifna::button>
    @endif
</div>
