@php($heading = $operator ? "Contact {$operator} support" : 'Contact support')
<x-layouts.app :title="$heading">
    <x-lifna::page-header :title="$heading" :subtitle="$organisation?->name"
        :breadcrumbs="[['label' => 'Help and support', 'url' => route('help.index')], ['label' => $heading]]" />

    <div class="max-w-2xl space-y-6">
        @if (! $available && $operator)
            <x-lifna::card :level="2" :title="$operator.' support can\'t take messages from Pilot just yet'">
                <p class="text-sm text-fg-muted">Please try again later. The <a href="{{ route('help.index') }}" class="font-medium text-accent-fg hover:underline">guides</a> cover most questions in the meantime.</p>
            </x-lifna::card>
        @elseif (! $available)
            <x-lifna::card :level="2" title="Support isn't set up here yet">
                <p class="text-sm text-fg-muted">This Pilot installation has no support address, so messages can't be sent from here. Your team's owner or admin will know who runs it. The <a href="{{ route('help.index') }}" class="font-medium text-accent-fg hover:underline">guides</a> may help in the meantime.</p>
            </x-lifna::card>
        @elseif (! $organisation)
            <x-lifna::card :level="2" title="Join a team first">
                <p class="text-sm text-fg-muted">Messages are sent on behalf of a team. Create or join one, then come back here.</p>
            </x-lifna::card>
        @else
            <x-lifna::card :level="2" subtitle="We read every message and reply by email.">
                <form method="POST" action="{{ route('support.store') }}" class="space-y-5">
                    @csrf
                    <input type="hidden" name="page_url" value="{{ old('page_url', $from) }}">
                    <div>
                        <x-lifna::label for="topic">What's it about?</x-lifna::label>
                        <select id="topic" name="topic" required class="block w-full rounded-control border-line-control text-sm shadow-surface focus:border-accent focus:ring-accent">
                            @foreach ($topics as $value => $label)
                                <option value="{{ $value }}" @selected(old('topic') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <x-lifna::field-error :messages="$errors->get('topic')" />
                    </div>
                    <div>
                        <x-lifna::label for="subject">Subject</x-lifna::label>
                        <x-lifna::input id="subject" name="subject" :value="old('subject')" required maxlength="150" :invalid="$errors->has('subject')" />
                        <x-lifna::field-error :messages="$errors->get('subject')" />
                    </div>
                    <div>
                        <x-lifna::label for="body">Message</x-lifna::label>
                        <textarea id="body" name="body" rows="7" required maxlength="5000"
                            placeholder="What were you trying to do, and what happened? A link to the task or repository helps."
                            @class([
                                'block w-full rounded-control text-sm shadow-surface',
                                'border-line-control focus:border-accent focus:ring-accent' => ! $errors->has('body'),
                                'border-danger-line focus:border-danger focus:ring-danger' => $errors->has('body'),
                            ])>{{ old('body') }}</textarea>
                        <x-lifna::field-error :messages="$errors->get('body')" />
                        <p class="mt-1 text-xs text-fg-muted">Please don't include passwords, API keys or other secrets. We'll reply to {{ auth()->user()->email }}.</p>
                    </div>
                    <x-lifna::button icon="lucide:send">Send message</x-lifna::button>
                </form>
            </x-lifna::card>

            @if ($recent->isNotEmpty())
                <x-lifna::card :level="2" title="Your recent messages" padding="p-0">
                    @foreach ($recent as $message)
                        <div class="flex items-center gap-3 border-t border-line px-5 py-3 first:border-t-0">
                            <iconify-icon icon="lucide:mail" class="text-fg-subtle"></iconify-icon>
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-medium text-fg">{{ $message->subject }}</p>
                                <p class="text-xs text-fg-muted">{{ $message->topicLabel() }} · sent {{ $message->created_at->diffForHumans() }}</p>
                            </div>
                            @unless ($message->emailed_at)
                                <x-lifna::badge tone="warning">Not delivered</x-lifna::badge>
                            @endunless
                        </div>
                    @endforeach
                </x-lifna::card>
            @endif
        @endif
    </div>
</x-layouts.app>
