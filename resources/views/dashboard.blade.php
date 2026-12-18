<x-layouts.app title="Dashboard">
    <x-lifna::page-header title="Dashboard" :subtitle="$organisation?->name">
        @if ($canCreate || $dashboard)
            <x-slot:actions>
                @if ($dashboard && $dashboard['projects']->isNotEmpty())
                    <x-lifna::button variant="ghost" icon="lucide:layout-dashboard" data-dashboard-customise>Arrange</x-lifna::button>
                @endif
                @if ($canCreate)
                    <x-lifna::button variant="secondary" :href="route('projects.create')" icon="lucide:plus">New project</x-lifna::button>
                @endif
            </x-slot:actions>
        @endif
    </x-lifna::page-header>

    @if (! $organisation)
        <x-lifna::card>
            <x-lifna::empty-state
                icon="lucide:users-round"
                title="You're not in a team"
                description="Ask a team owner or admin to invite you again, or start a team of your own.">
                <x-slot:action>
                    <x-lifna::button :href="route('teams.create')" icon="lucide:plus">New team</x-lifna::button>
                </x-slot:action>
            </x-lifna::empty-state>
        </x-lifna::card>
    @elseif (! $dashboard || $dashboard['projects']->isEmpty())
        <x-lifna::card>
            <x-lifna::empty-state
                icon="lucide:rocket"
                title="Create your first project"
                description="A project groups the repositories and tasks you'll hand to Pilot. You approve every plan and pull request.">
                @if ($canCreate)
                    <x-slot:action>
                        <x-lifna::button :href="route('projects.create')" icon="lucide:plus">New project</x-lifna::button>
                    </x-slot:action>
                @endif
            </x-lifna::empty-state>
        </x-lifna::card>
    @else
        @php
            $money = fn (float $amount) => \App\Services\Reports\AiCurrency::format($amount);
            $stats = $dashboard['stats'];
            $spend = $dashboard['spend'];
        @endphp

        <div class="space-y-6">
            @if ($dashboard['setup'] !== [])
                <x-lifna::card title="Finish setting up Pilot" subtitle="A few steps before the agent can plan and open pull requests." tone="accent">
                    <ul class="grid gap-2 sm:grid-cols-2">
                        @foreach ($dashboard['setup'] as $step)
                            <li>
                                <a href="{{ $step['url'] }}" class="flex items-center gap-3 rounded-lg border border-slate-200 px-3 py-2.5 text-sm hover:border-purple-200 hover:bg-purple-50">
                                    <iconify-icon icon="{{ $step['done'] ? 'lucide:circle-check' : 'lucide:circle' }}" @class(['text-lg', 'text-emerald-600' => $step['done'], 'text-slate-300' => ! $step['done']])></iconify-icon>
                                    <span @class(['flex-1', 'text-slate-500 line-through' => $step['done'], 'font-medium text-slate-800' => ! $step['done']])>{{ $step['label'] }}</span>
                                    @unless ($step['done'])
                                        <iconify-icon icon="lucide:chevron-right" class="text-slate-300"></iconify-icon>
                                    @endunless
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </x-lifna::card>
            @endif

            @php($layout = $dashboard['layout'])
            <div data-dashboard>
                <x-lifna::card title="Arrange your Dashboard" subtitle="Drag cards by their handle or use the arrows. Only you see this layout." tone="accent" class="mb-6 hidden" data-dashboard-editor>
                    <x-slot:actions>
                        <form method="POST" action="{{ route('dashboard.layout.reset') }}">
                            @csrf
                            @method('DELETE')
                            <x-lifna::button type="submit" variant="ghost" size="sm" icon="lucide:rotate-ccw">Reset to standard</x-lifna::button>
                        </form>
                        <x-lifna::button variant="secondary" size="sm" :href="route('dashboard')">Cancel</x-lifna::button>
                        <form method="POST" action="{{ route('dashboard.layout') }}" data-dashboard-form>
                            @csrf
                            @method('PUT')
                            <x-lifna::button type="submit" size="sm" icon="lucide:check">Save layout</x-lifna::button>
                        </form>
                    </x-slot:actions>
                    <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Add a card</p>
                    <ul class="grid gap-2 sm:grid-cols-2" data-dashboard-tray>
                        @foreach ([...$layout['main'], ...$layout['side'], ...$layout['hidden']] as $card)
                            @php($definition = \App\Services\Reports\DashboardLayout::CARDS[$card])
                            <li @class(['hidden' => ! in_array($card, $layout['hidden'], true)]) data-dashboard-add="{{ $card }}">
                                <button type="button" class="flex w-full items-center gap-3 rounded-lg border border-dashed border-slate-300 bg-white px-3 py-2.5 text-left text-sm hover:border-purple-300 hover:bg-purple-50">
                                    <iconify-icon icon="lucide:plus" class="text-lg text-purple-600"></iconify-icon>
                                    <span class="min-w-0 flex-1">
                                        <span class="block font-medium text-slate-800">{{ $definition['title'] }}</span>
                                        <span class="block text-xs text-slate-500">{{ $definition['description'] }}</span>
                                    </span>
                                </button>
                            </li>
                        @endforeach
                    </ul>
                    <p @class(['text-sm text-slate-500', 'hidden' => $layout['hidden'] !== []]) data-dashboard-tray-empty>Every card is on your Dashboard. Hide one to see it here.</p>
                </x-lifna::card>

                <div class="grid gap-6 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                    @foreach ([\App\Services\Reports\DashboardLayout::MAIN, \App\Services\Reports\DashboardLayout::SIDE] as $column)
                        <div class="space-y-6" data-dashboard-column="{{ $column }}">
                            @foreach ($layout[$column] as $card)
                                @include('dashboard.card', ['card' => $card, 'placeholder' => false])
                            @endforeach
                        </div>
                    @endforeach
                </div>

                {{-- Cards that are hidden are only named here, so they cost nothing to load until someone adds them. --}}
                <div class="hidden" data-dashboard-parked>
                    @foreach ($layout['hidden'] as $card)
                        @include('dashboard.card', ['card' => $card, 'placeholder' => true])
                    @endforeach
                </div>
            </div>
        </div>

        @include('projects.partials.ticket-preview-dialog')
    @endif
</x-layouts.app>
