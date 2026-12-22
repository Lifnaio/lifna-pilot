<x-lifna::card :level="2" title="Pick up next" subtitle="Tickets assigned to you in Jira, GitHub and GitLab that nobody has picked up yet." padding="p-0" data-pick-up-next>
    <div data-lazy-fragment="{{ route('dashboard.tickets') }}" data-lazy-error="Your tickets could not be loaded. Try a project's Tickets tab.">
        <p class="flex items-center gap-2 px-6 pb-5 text-sm text-fg-muted" data-lazy-loading>
            <iconify-icon icon="lucide:loader-circle" class="animate-spin"></iconify-icon> Looking for your tickets…
        </p>
    </div>
</x-lifna::card>
