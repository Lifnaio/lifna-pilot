<x-settings-page current="integrations" title="Figma" :subtitle="$organisation->name">
    <div class="space-y-6">
        @unless ($configured)
            <x-lifna::card :level="2" title="Figma isn't set up on this Pilot yet">
                <p class="text-sm text-fg-muted">Whoever runs this Pilot needs to register a Figma OAuth app and set <code>FIGMA_CLIENT_ID</code> and <code>FIGMA_CLIENT_SECRET</code>. The steps are in <code>docs/figma.md</code>.</p>
            </x-lifna::card>
        @else
            <x-lifna::card :level="2" title="Your Figma account" subtitle="Each person connects their own, so Pilot can only open designs that you can open.">
                <x-slot:actions><x-lifna::brand-logo brand="figma" size="lg" /></x-slot:actions>
                @if ($connection)
                    <div class="flex flex-wrap items-center gap-3">
                        <x-lifna::badge tone="success">Connected</x-lifna::badge>
                        <p class="min-w-0 flex-[1_1_13rem] text-sm text-fg-muted">Connected as <span class="font-medium text-fg">{{ $connection->name }}</span> {{ $connection->created_at->diffForHumans() }}.</p>
                        <form method="POST" action="{{ route('settings.figma.destroy') }}">
                            @csrf
                            @method('DELETE')
                            <x-lifna::button variant="ghost" size="sm" icon="lucide:unplug">Disconnect</x-lifna::button>
                        </form>
                    </div>
                    @if ($connection->isPaused())
                        <p class="mt-3 flex items-start gap-1.5 text-sm text-fg"><iconify-icon icon="lucide:clock" class="mt-0.5 flex-shrink-0 text-fg-muted" aria-hidden="true"></iconify-icon><span>Figma has paused reads for your account. Pilot can open designs with it again {{ \App\Services\Figma\FigmaPaused::when($connection->paused_until) }}. Designs already on tasks still show.</span></p>
                    @endif
                @else
                    <p class="mb-4 text-sm text-fg-muted">Sign in with Figma and agree to let Pilot read your files. Pilot can't edit, comment on or share anything in Figma.</p>
                    <x-figma.connect-button />
                @endif
            </x-lifna::card>
            <x-lifna::card :level="2" :title="$connection ? 'Add a design to a task' : 'What happens with a design'">
                <ul class="space-y-3 text-sm">
                    @foreach ([
                        ['lucide:link', 'Paste a Figma link', 'In the message box or in Task details. Links in a Jira ticket are found for you.'],
                        ['lucide:users', 'Everyone on the task sees the picture', 'They need their own Figma access to open the file itself.'],
                        ['lucide:sparkles', 'It goes to your AI provider', 'Pilot sends the picture, sizes, colours and text of that frame, and nothing else in the file. This follows your AI policy.'],
                    ] as [$icon, $title, $text])
                        <li class="flex items-start gap-3">
                            <iconify-icon icon="{{ $icon }}" class="mt-0.5 flex-shrink-0 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                            <div class="min-w-0"><p class="font-medium text-fg">{{ $title }}</p><p class="text-fg-muted">{{ $text }}</p></div>
                        </li>
                    @endforeach
                </ul>
                <p class="mt-4 text-xs text-fg-muted">On a View or Collab seat, Figma lets an app open files about 20 times a month. Pilot uses two for each new or changed design, and shows its saved copy the rest of the time.</p>
            </x-lifna::card>
        @endunless
    </div>
</x-settings-page>
