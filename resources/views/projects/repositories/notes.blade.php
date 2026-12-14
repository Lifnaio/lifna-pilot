<x-layouts.app :title="'Notes · '.$repository->full_name">
    <x-lifna::page-header title="Repository notes" :subtitle="$repository->full_name" icon="lucide:notebook-pen"
        :breadcrumbs="[['label' => 'Projects', 'url' => route('projects.index')], ['label' => $project->name, 'url' => route('projects.show', $project)], ['label' => $repository->full_name]]" />

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="lg:col-span-2">
            <x-lifna::card title="What Pilot knows about this repository"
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
                                'block w-full rounded-lg font-mono text-sm shadow-sm',
                                'border-slate-300 focus:border-purple-700 focus:ring-purple-700' => ! $errors->has('body'),
                                'border-red-300 focus:border-red-600 focus:ring-red-600' => $errors->has('body'),
                            ])>{{ old('body', $current?->body) }}</textarea>
                        <x-lifna::field-error :messages="$errors->get('body')" />
                        <p class="text-xs text-slate-500">Keep it short: up to {{ number_format(\App\Services\Repositories\RepositoryNotes::MAX_CHARS) }} characters. Don't add names, email addresses, client details or secrets.</p>
                        <div class="flex gap-2">
                            <x-lifna::button icon="lucide:save">Save notes</x-lifna::button>
                            <x-lifna::button variant="ghost" :href="route('projects.repositories.notes', [$project, $repository])">Cancel</x-lifna::button>
                        </div>
                    </form>
                @elseif ($current && ! $current->isEmpty())
                    <div class="text-sm leading-relaxed text-slate-800
                        [&_a]:text-purple-700 [&_a]:underline [&_code]:rounded [&_code]:bg-slate-100 [&_code]:px-1 [&_code]:text-[0.85em] [&_h1]:mt-3 [&_h1]:font-semibold [&_h2]:mt-3 [&_h2]:font-semibold [&_h3]:mt-3 [&_h3]:font-semibold
                        [&_li]:my-0.5 [&_ol]:my-2 [&_ol]:list-decimal [&_ol]:pl-5 [&_p]:my-2 [&_pre]:my-2 [&_pre]:overflow-x-auto [&_pre]:rounded-lg [&_pre]:bg-slate-900 [&_pre]:p-3 [&_pre]:text-slate-100 [&_pre_code]:bg-transparent [&_pre_code]:p-0 [&_ul]:my-2 [&_ul]:list-disc [&_ul]:pl-5 [&>*:first-child]:mt-0 [&>*:last-child]:mb-0">
                        {!! \Illuminate\Support\Str::markdown($current->body, ['html_input' => 'escape', 'allow_unsafe_links' => false]) !!}
                    </div>
                    @if ($canEdit)
                        <form method="POST" action="{{ route('projects.repositories.notes.clear', [$project, $repository]) }}" class="mt-6 border-t border-slate-100 pt-4">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="inline-flex items-center gap-1.5 text-xs font-medium text-slate-500 hover:text-red-600">
                                <iconify-icon icon="lucide:eraser"></iconify-icon> Clear notes
                            </button>
                            <span class="text-xs text-slate-400">You can restore them from the history.</span>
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

        <x-lifna::card class="self-start" title="History" subtitle="Every change is kept. Restoring a version adds it as a new one." padding="p-0">
            @forelse ($history as $version)
                <div class="flex items-start gap-3 border-b border-slate-100 px-5 py-3 last:border-0">
                    <iconify-icon icon="{{ match ($version->reason) {
                        \App\Models\RepositoryNote::REASON_LEARNED => 'lucide:git-merge',
                        \App\Models\RepositoryNote::REASON_BUILT => 'lucide:sparkles',
                        \App\Models\RepositoryNote::REASON_CLEARED => 'lucide:eraser',
                        \App\Models\RepositoryNote::REASON_RESTORED => 'lucide:history',
                        default => 'lucide:pencil',
                    } }}" class="mt-0.5 text-slate-400"></iconify-icon>
                    <div class="min-w-0 flex-1">
                        <p class="text-sm text-slate-800">{{ $version->reasonLabel() }}</p>
                        <p class="text-xs text-slate-500">
                            {{ $version->created_at->diffForHumans() }}
                            @if ($version->model) · about ${{ number_format($version->estimatedCost(), 3) }} @endif
                            @if ($loop->first) · current @endif
                        </p>
                    </div>
                    @if ($canEdit && ! $loop->first && ! $version->isEmpty())
                        <form method="POST" action="{{ route('projects.repositories.notes.restore', [$project, $repository, $version]) }}">
                            @csrf
                            <button type="submit" class="rounded-md px-2 py-1 text-xs font-medium text-purple-700 hover:bg-purple-50" aria-label="Restore the version from {{ $version->created_at->toDayDateTimeString() }}">Restore</button>
                        </form>
                    @endif
                </div>
            @empty
                <p class="px-5 py-4 text-sm text-slate-500">Nothing yet.</p>
            @endforelse
        </x-lifna::card>
    </div>
</x-layouts.app>
