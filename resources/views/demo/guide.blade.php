<x-layouts.app title="Demonstration guide">
    <x-lifna::page-header title="Demonstration guide" subtitle="This is a demonstration environment. Git hosts, Jira, Claude, previews and email are simulated, and nothing leaves this server." icon="lucide:flask-conical" />

    <div class="space-y-6">
        <x-lifna::card :level="2" title="Scenarios" subtitle="Each one matches a screen in the approved designs. Tasks you can't open are shown without a link, as Pilot would hide them from you.">
            <ul class="divide-y divide-line">
                @forelse ($scenarios as $scenario)
                    <li class="flex flex-col gap-1 py-3 sm:flex-row sm:items-baseline sm:justify-between sm:gap-4">
                        <div class="min-w-0">
                            @if ($scenario['url'])
                                <a href="{{ $scenario['url'] }}" class="font-medium text-accent-fg hover:underline">{{ $scenario['title'] }}</a>
                            @else
                                <span class="font-medium text-fg">{{ $scenario['title'] }}</span>
                                <x-lifna::badge class="ml-1">Not visible to you</x-lifna::badge>
                            @endif
                            <p class="mt-0.5 text-sm text-fg-muted">{{ $scenario['what'] }}</p>
                        </div>
                        <span class="flex-shrink-0 text-xs text-fg-muted">Try as {{ $scenario['persona'] }}</span>
                    </li>
                @empty
                    <li class="py-3 text-sm text-fg-muted">No scenarios yet. Run <code>php artisan lifna:demo:seed</code>.</li>
                @endforelse
            </ul>
        </x-lifna::card>

        <x-lifna::card :level="2" title="Test accounts" subtitle="Every account uses the shared demonstration password set in the environment (PILOT_DEMO_PASSWORD).">
            {{-- Focusable, so keyboard users can scroll the table sideways on a phone. --}}
            <x-lifna::table caption="Test accounts" :stack="false" class="!rounded-none !border-0 !shadow-none">
                <thead class="text-left text-xs text-fg-muted">
                    <tr><th scope="col" class="py-2 pr-4 font-medium">Person</th><th scope="col" class="py-2 pr-4 font-medium">Email</th><th scope="col" class="py-2 pr-4 font-medium">Role</th><th scope="col" class="py-2 font-medium">What to try</th></tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach ($people as $key => $person)
                        <tr @class(['bg-subtle' => $me === $key])>
                            <td class="py-2 pr-4 font-medium text-fg">{{ $person['name'] }} @if ($me === $key)<span class="sr-only">(you)</span><x-lifna::badge tone="accent">You</x-lifna::badge>@endif</td>
                            <td class="py-2 pr-4 font-mono text-xs">{{ $person['email'] }}</td>
                            <td class="py-2 pr-4">{{ $person['super_admin'] ?? false ? 'Super admin' : ($person['role'] ? Str::headline($person['role']) : 'No team role') }}</td>
                            <td class="py-2 text-fg-muted">{{ $person['about'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-lifna::table>
        </x-lifna::card>

        <x-lifna::card :level="2" title="Simulated services">
            <ul class="space-y-2 text-sm">
                <li><a href="{{ route('demo.outbox') }}" class="font-medium text-accent-fg hover:underline">Your email</a>: messages Pilot would have emailed you.</li>
                <li><a href="{{ route('demo.jira.site') }}" class="font-medium text-accent-fg hover:underline">Simulated Jira</a>: move or assign tickets, then see Pilot follow.</li>
                <li>Pull requests open on a simulated GitHub page from Task details, where you can merge, review and re-run checks.</li>
                <li>Claude replies and code changes are scripted, so no AI provider is called and nothing is charged.</li>
            </ul>
        </x-lifna::card>

        {{-- So a tester can tell whether the latest push is what they are looking at. --}}
        <p class="text-sm text-fg-muted" data-running-commit>
            @if ($commit)
                Running commit <span class="font-mono text-fg">{{ $commit }}</span>. Compare it with the latest commit on the pull request.
            @else
                This copy of Pilot can't tell which commit it was built from.
            @endif
        </p>
    </div>
</x-layouts.app>
