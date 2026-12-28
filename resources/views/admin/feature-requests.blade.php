<x-layouts.app title="Feature requests · Super admin" admin="feature-requests">
    <x-lifna::page-header title="Feature requests" :subtitle="'What people have asked for. Added ones become issues in '.$repository.'.'" />

    @error('request')
        <x-lifna::alert tone="danger" class="mb-6">{{ $message }}</x-lifna::alert>
    @enderror

    <div class="space-y-6">
        @unless ($canPublish)
            <x-lifna::alert tone="warning" title="Pilot can't add issues to {{ $repository }}">Install the Pilot GitHub App on it. Until then, create the issue on GitHub yourself and link it here.</x-lifna::alert>
        @endunless

        @forelse ($pending as $item)
            @php($retry = (int) old('request_id') === $item->id)
            <x-lifna::card :level="2" :title="$item->title" :subtitle="($item->user?->name ?? 'Someone who has left').' · '.$item->created_at->diffForHumans()" data-feature-request="{{ $item->id }}">
                <div class="space-y-5">
                    @if ($canPublish)
                        <form method="POST" action="{{ route('admin.feature-requests.publish', $item) }}" class="space-y-4">
                            @csrf
                            <input type="hidden" name="request_id" value="{{ $item->id }}">
                            <div>
                                <x-lifna::label for="title-{{ $item->id }}">Title on GitHub</x-lifna::label>
                                <x-lifna::input id="title-{{ $item->id }}" name="title" :value="$retry ? old('title', $item->title) : $item->title" required maxlength="150" :invalid="$retry && $errors->has('title')" />
                                @if ($retry)<x-lifna::field-error :messages="$errors->get('title')" />@endif
                            </div>
                            <div>
                                <x-lifna::label for="body-{{ $item->id }}">Description on GitHub</x-lifna::label>
                                <x-lifna::textarea id="body-{{ $item->id }}" name="body" rows="5" required maxlength="5000" :error="$retry ? $errors->get('body') : []">{{ $retry ? old('body', $item->body) : $item->body }}</x-lifna::textarea>
                                <p class="mt-1 text-xs text-fg-muted">Anyone who can see the repository can read this. Take out names, client details and anything private first.</p>
                            </div>
                            <x-lifna::button icon="lucide:plus">Add to GitHub</x-lifna::button>
                        </form>
                    @else
                        <p class="whitespace-pre-line break-words text-sm text-fg">{{ $item->body }}</p>
                    @endif

                    <div class="grid gap-5 border-t border-line pt-5 sm:grid-cols-2">
                        <form method="POST" action="{{ route('admin.feature-requests.link', $item) }}">
                            @csrf
                            <input type="hidden" name="request_id" value="{{ $item->id }}">
                            <x-lifna::label for="issue-{{ $item->id }}">Already an issue? Its number</x-lifna::label>
                            <div class="flex gap-2">
                                <x-lifna::input id="issue-{{ $item->id }}" name="issue_number" type="number" min="1" required :value="$retry ? old('issue_number') : null" :invalid="$retry && $errors->has('issue_number')" />
                                <x-lifna::button variant="secondary" class="flex-shrink-0">Link</x-lifna::button>
                            </div>
                            @if ($retry)<x-lifna::field-error :messages="$errors->get('issue_number')" />@endif
                        </form>
                        <form method="POST" action="{{ route('admin.feature-requests.decline', $item) }}">
                            @csrf
                            <input type="hidden" name="request_id" value="{{ $item->id }}">
                            <x-lifna::label for="reply-{{ $item->id }}">Not planned? Tell them why (optional)</x-lifna::label>
                            <div class="flex gap-2">
                                <x-lifna::input id="reply-{{ $item->id }}" name="reply" maxlength="500" :value="$retry ? old('reply') : null" :invalid="$retry && $errors->has('reply')" />
                                <x-lifna::button variant="secondary" class="flex-shrink-0">Decline</x-lifna::button>
                            </div>
                            @if ($retry)<x-lifna::field-error :messages="$errors->get('reply')" />@endif
                        </form>
                    </div>
                </div>
            </x-lifna::card>
        @empty
            <x-lifna::card :level="2">
                <x-lifna::empty-state icon="lucide:lightbulb" title="No requests waiting" description="New ones appear here when someone sends them from What's new." />
            </x-lifna::card>
        @endforelse
        @include('admin.partials.pager', ['paginator' => $pending])

        @if ($decided->isNotEmpty())
            <x-lifna::card :level="2" title="Dealt with recently" padding="p-0">
                <ul class="divide-y divide-line border-t border-line">
                    @foreach ($decided as $item)
                        <li class="flex items-center justify-between gap-3 px-5 py-2.5 text-sm">
                            <span class="min-w-0 truncate text-fg">{{ $item->title }}</span>
                            <span class="flex-shrink-0 text-fg-muted">{{ $item->status === \App\Models\FeatureRequest::ADDED ? '#'.$item->issue_number : 'Not planned' }}</span>
                        </li>
                    @endforeach
                </ul>
            </x-lifna::card>
        @endif
    </div>
</x-layouts.app>
