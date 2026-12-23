@php($S = \App\Services\Testing\Suites::class)
<x-monitoring.page area="testing" title="Testing" pageTitle="Test suites" subtitle="The automated tests each repository has, and how far Pilot supports each kind." current="suites">
    @if (! $available)<div class="mb-8"><x-testing.unavailable /></div>
    @else
        @forelse ($suites as $repository => $group)
            <section class="mb-6" aria-labelledby="suites-{{ $loop->index }}">
                <h2 id="suites-{{ $loop->index }}" class="mb-2 break-all text-sm font-semibold text-fg">{{ $repository }}</h2>
                <div class="divide-y divide-line overflow-hidden rounded-card border border-line bg-surface shadow-surface">
                    @foreach ($group as $suite)
                        <x-lifna::disclosure :id="'suite-'.$suite['key']" :title="$suite['name']" :framed="false" :summary="$S::label($suite['type']).' · '.lcfirst($S::TRIGGERS[$suite['trigger']])" data-suite="{{ $suite['state'] }}">
                            <x-slot:aside>
                                @if ($suite['state'] === 'off')<x-monitoring.status :of="null" label="Off" tone="pending" />
                                @elseif ($suite['state'] === 'disconnected')<x-monitoring.status :of="null" label="Disconnected" tone="danger" />
                                @elseif ($suite['run'])<x-monitoring.status :of="$suite['run']" />
                                @else<x-monitoring.status :of="null" label="Never run" tone="pending" />@endif
                            </x-slot:aside>
                            <div class="border-t border-line px-4 py-4 text-sm sm:px-5">
                                @if ($suite['state'] === 'disconnected')<x-lifna::alert tone="warning" class="mb-4" title="Pilot can't find this suite's check" :live="false">The last 6 commits have no check called “{{ $suite['name'] }}”. It may have been renamed in CI, so its result isn't known.</x-lifna::alert>@endif
                                <dl class="grid gap-x-6 gap-y-2 sm:grid-cols-3">
                                    <div><dt class="text-xs text-fg-muted">Command in CI</dt><dd class="font-mono text-xs text-fg [overflow-wrap:anywhere]">{{ $suite['command'] }}</dd></div>
                                    <div><dt class="text-xs text-fg-muted">Support</dt><dd class="text-fg">{{ $S::SUPPORT[$kinds[$suite['type']]['support']][0] }}</dd></div>
                                    <div><dt class="text-xs text-fg-muted">Latest run</dt><dd class="text-fg">@if ($suite['run'])<a class="underline underline-offset-2" href="{{ route('testing.runs.show', $suite['run']->key) }}">{{ $suite['run']->startedAt->diffForHumans() }}</a>@else None @endif</dd></div>
                                </dl>
                                @if ($canManage)
                                    <form method="POST" action="{{ route('testing.suites.update', $suite['key']) }}" class="mt-4 flex flex-wrap items-end gap-x-6 gap-y-4 border-t border-line pt-4">@csrf @method('PUT')
                                        <div class="w-full sm:w-52"><x-lifna::label :for="$suite['key'].'-trigger'">Runs</x-lifna::label><x-lifna::select :id="$suite['key'].'-trigger'" name="trigger">@foreach ($S::TRIGGERS as $value => $label)<option value="{{ $value }}" @selected($suite['trigger'] === $value)>{{ $label }}</option>@endforeach</x-lifna::select></div>
                                        <div class="w-40"><x-lifna::label :for="$suite['key'].'-timeout'">Stop after (minutes)</x-lifna::label><x-lifna::input :id="$suite['key'].'-timeout'" name="timeout" type="number" min="1" max="60" :value="$suite['timeout']" /></div>
                                        <div><input type="hidden" name="enabled" value="0"><input type="hidden" name="required" value="0">
                                            <x-lifna::checkbox name="enabled" value="1" :checked="$suite['enabled']" label="Show its results in Pilot" /><x-lifna::checkbox name="required" value="1" :checked="$suite['required']" label="Must pass before a task is ready to merge" /></div>
                                        <x-lifna::button size="sm">Save<span class="sr-only"> {{ $suite['name'] }}</span></x-lifna::button>
                                    </form>
                                @endif
                            </div>
                        </x-lifna::disclosure>
                    @endforeach
                </div>
            </section>
        @empty
            <x-lifna::card padding="p-0" class="mb-8"><x-lifna::empty-state icon="lucide:list-checks" title="No test suites found" :level="2" description="None of the repositories you can open has a suite Pilot recognises in its CI." /></x-lifna::card>
        @endforelse
    @endif
    <section class="mt-8" aria-labelledby="kinds">
        <x-monitoring.heading id="kinds" title="What Pilot supports" />
        <x-lifna::table caption="Kinds of test and how far Pilot supports them">
            <thead class="border-b border-line text-left text-xs text-fg-muted"><tr>@foreach (['Kind', 'Support', 'How it works'] as $column)<th scope="col" class="px-4 py-2 font-medium">{{ $column }}</th>@endforeach</tr></thead>
            <tbody class="divide-y divide-line">@foreach ($kinds as $kind)
                <tr class="align-top"><td class="px-4 py-2.5" data-primary data-label="Kind"><span class="font-medium text-fg">{{ $kind['label'] }}</span><span class="block text-xs text-fg-muted">{{ $kind['what'] }}</span></td>
                    <td class="whitespace-nowrap px-4 py-2.5" data-label="Support"><x-monitoring.status :of="null" :label="$S::SUPPORT[$kind['support']][0]" :tone="$S::SUPPORT[$kind['support']][1]" /></td><td class="px-4 py-2.5 text-fg-muted" data-label="How it works">{{ $kind['how'] }}</td></tr>@endforeach</tbody>
        </x-lifna::table>
    </section>
</x-monitoring.page>
