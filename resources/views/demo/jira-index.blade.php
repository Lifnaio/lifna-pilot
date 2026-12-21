<x-layouts.app title="Simulated Jira">
    <x-lifna::page-header title="Simulated Jira" subtitle="Tickets on the demonstration Jira site. Move or assign one and Pilot follows, as it would with a real site." :breadcrumbs="[['label' => 'Demonstration guide', 'url' => route('demo.guide')], ['label' => 'Simulated Jira']]" />

    <x-lifna::card :level="2" padding="p-0">
        <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Tickets">
            <table class="w-full text-left text-sm">
                <thead class="text-xs text-fg-muted"><tr><th scope="col" class="px-4 py-2 font-medium">Key</th><th scope="col" class="px-4 py-2 font-medium">Summary</th><th scope="col" class="px-4 py-2 font-medium">Status</th><th scope="col" class="px-4 py-2 font-medium">Assignee</th></tr></thead>
                <tbody class="divide-y divide-line">
                    @foreach ($tickets as $key => $ticket)
                        <tr>
                            <td class="whitespace-nowrap px-4 py-2"><a href="{{ route('demo.jira.ticket', $key) }}" class="font-mono text-xs font-medium text-accent-fg hover:underline">{{ $key }}</a></td>
                            <td class="px-4 py-2 text-fg">{{ $ticket['summary'] }}</td>
                            <td class="whitespace-nowrap px-4 py-2"><x-lifna::badge>{{ $ticket['status'] }}</x-lifna::badge></td>
                            <td class="whitespace-nowrap px-4 py-2 text-fg-muted">{{ $ticket['assignee'] ? ($people[$ticket['assignee']]['name'] ?? $ticket['assignee']) : 'Unassigned' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-lifna::card>
</x-layouts.app>
