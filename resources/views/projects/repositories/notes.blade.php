<x-layouts.app :title="'Notes · '.$repository->full_name">
    <x-lifna::page-header title="Repository notes" :subtitle="$repository->full_name" icon="lucide:notebook-pen"
        :breadcrumbs="[['label' => 'Repositories', 'url' => route('repositories.index')], ['label' => $project->name, 'url' => route('projects.show', $project)], ['label' => $repository->full_name]]" />

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="lg:col-span-2">
            <x-lifna::card :level="2" title="What Pilot knows about this repository"
                subtitle="The agent reads these notes at the start of every task. Pilot updates them after each merged pull request, and everyone on the team can see them.">
                @if ($canEdit && ! $editing)
                    <x-slot:actions>
                        <div class="flex gap-2">
                            @if ($current && ! $current->isEmpty())
                                <x-lifna::button variant="secondary" size="sm" icon="lucide:pencil" :href="route('projects.repositories.notes', [$project, $repository, 'edit' => 1])">Edit</x-lifna::button>
                            @endif
                            @if ($enabled)
                                <form method="POST" action="{{ route('projects.repositories.notes.build', [$project, $repository]) }}">
                                    @csrf
                                    <x-lifna::button variant="secondary" size="sm" icon="lucide:sparkles">{{ $current && ! $current->isEmpty() ? 'Rebuild from the code' : 'Build notes' }}</x-lifna::button>
                                </form>
                            @endif
                        </div>
                    </x-slot:actions>
                @endif

                @if ($editing && $canEdit)
                    <form method="POST" action="{{ route('projects.repositories.notes.update', [$project, $repository]) }}" class="space-y-4">
                        @csrf
                        @method('PUT')
                        <x-lifna::label for="body">Notes (Markdown)</x-lifna::label>
                        <textarea id="body" name="body" rows="22" required maxlength="{{ \App\Services\Repositories\RepositoryNotes::MAX_CHARS }}"
                            @class([
                                'block w-full rounded-control font-mono text-sm shadow-surface',
                                'border-line-control focus:border-accent focus:ring-accent' => ! $errors->has('body'),
                                'border-danger-line focus:border-danger focus:ring-danger' => $errors->has('body'),
                            ])>{{ old('body', $current?->body) }}</textarea>
                        <x-lifna::field-error :messages="$errors->get('body')" />
                        <p class="text-xs text-fg-muted">Keep it short: up to {{ number_format(\App\Services\Repositories\RepositoryNotes::MAX_CHARS) }} characters. Don't add names, email addresses, client details or secrets.</p>
                        <div class="flex gap-2">
                            <x-lifna::button icon="lucide:save">Save notes</x-lifna::button>
                            <x-lifna::button variant="ghost" :href="route('projects.repositories.notes', [$project, $repository])">Cancel</x-lifna::button>
                        </div>
                    </form>
                @elseif ($current && ! $current->isEmpty())
                    <div class="text-sm leading-relaxed text-fg
                        [&_a]:text-accent-fg [&_a]:underline [&_code]:rounded [&_code]:bg-subtle [&_code]:px-1 [&_code]:text-[0.85em] [&_h1]:mt-3 [&_h1]:font-semibold [&_h2]:mt-3 [&_h2]:font-semibold [&_h3]:mt-3 [&_h3]:font-semibold
                        [&_li]:my-0.5 [&_ol]:my-2 [&_ol]:list-decimal [&_ol]:pl-5 [&_p]:my-2 [&_pre]:my-2 [&_pre]:overflow-x-auto [&_pre]:rounded-control [&_pre]:bg-subtle [&_pre]:p-3 [&_pre]:text-fg [&_pre_code]:bg-transparent [&_pre_code]:p-0 [&_ul]:my-2 [&_ul]:list-disc [&_ul]:pl-5 [&>*:first-child]:mt-0 [&>*:last-child]:mb-0">
                        {!! \Illuminate\Support\Str::markdown($current->body, ['html_input' => 'escape', 'allow_unsafe_links' => false]) !!}
                    </div>
                    @if ($canEdit)
                        <form method="POST" action="{{ route('projects.repositories.notes.clear', [$project, $repository]) }}" class="mt-6 border-t border-line pt-4">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="inline-flex items-center gap-1.5 text-xs font-medium text-fg-muted hover:text-danger-fg">
                                <iconify-icon icon="lucide:eraser"></iconify-icon> Clear notes
                            </button>
                            <span class="text-xs text-fg-subtle">You can restore them from the history.</span>
                        </form>
                    @endif
                @else
                    <x-lifna::empty-state icon="lucide:notebook" title="No notes yet"
                        :description="$enabled
                            ? 'Pilot writes notes about this repository after its first merged pull request: how it is laid out, how to build and test it, its conventions and lessons from past tasks. You can also build them from the code now.'
                            : 'Repository notes are turned off on this installation.'" />
                @endif
            </x-lifna::card>
        </div>

        <x-lifna::card :level="2" class="self-start" title="History" subtitle="Every change is kept. Restoring a version adds it as a new one." padding="p-0">
            @forelse ($history as $version)
                <div class="flex items-start gap-3 border-b border-line px-5 py-3 last:border-0">
                    <iconify-icon icon="{{ match ($version->reason) {
                        \App\Models\RepositoryNote::REASON_LEARNED => 'lucide:git-merge',
                        \App\Models\RepositoryNote::REASON_BUILT => 'lucide:sparkles',
                        \App\Models\RepositoryNote::REASON_CLEARED => 'lucide:eraser',
                        \App\Models\RepositoryNote::REASON_RESTORED => 'lucide:history',
                        default => 'lucide:pencil',
                    } }}" class="mt-0.5 text-fg-subtle"></iconify-icon>
                    <div class="min-w-0 flex-1">
                        <p class="text-sm text-fg">{{ $version->reasonLabel() }}</p>
                        <p class="text-xs text-fg-muted">
                            {{ $version->created_at->diffForHumans() }}
                            @if ($version->model) · about ${{ number_format($version->estimatedCost(), 3) }} @endif
                            @if ($loop->first) · current @endif
                        </p>
                    </div>
                    @if ($canEdit && ! $loop->first && ! $version->isEmpty())
                        <form method="POST" action="{{ route('projects.repositories.notes.restore', [$project, $repository, $version]) }}">
                            @csrf
                            <button type="submit" class="rounded-control px-2 py-1 text-xs font-medium text-accent-fg hover:bg-subtle" aria-label="Restore the version from {{ $version->created_at->toDayDateTimeString() }}">Restore</button>
                        </form>
                    @endif
                </div>
            @empty
                <p class="px-5 py-4 text-sm text-fg-muted">Nothing yet.</p>
            @endforelse
        </x-lifna::card>
    </div>
</x-layouts.app>
