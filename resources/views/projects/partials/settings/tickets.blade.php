<section id="tickets" class="scroll-mt-6 space-y-4" aria-labelledby="tickets-heading">
    <div>
        <h2 id="tickets-heading" class="text-base font-semibold text-slate-900">Issues</h2>
        <p class="mt-1 text-sm text-slate-600">Which GitHub and GitLab issues appear on the Tickets tab to pick up.</p>
    </div>

    <x-lifna::card padding="p-0" data-ticket-settings>
        @foreach ($repositories as $repository)
            @php($mine = old('form') === 'tickets-'.$repository->id)
            <form method="POST" action="{{ route('projects.repositories.tickets', [$project, $repository]) }}" class="space-y-4 border-t border-slate-100 px-5 py-5 first:border-t-0">
                @csrf
                @method('PUT')
                <input type="hidden" name="form" value="tickets-{{ $repository->id }}">
                <h3 class="flex items-center gap-2 text-sm font-semibold text-slate-900">
                    <iconify-icon icon="{{ $repository->isGitLab() ? 'lucide:gitlab' : 'lucide:github' }}" class="text-slate-400"></iconify-icon>{{ $repository->full_name }}
                </h3>
                @php($show = (string) ($mine ? old('show_issues') : (int) $repository->show_issues))
                <fieldset>
                    <legend class="sr-only">{{ $repository->providerName() }} issues</legend>
                    <div class="flex flex-wrap gap-4 text-sm text-slate-700">
                        <label class="inline-flex items-center gap-2"><input type="radio" name="show_issues" value="1" @checked($show === '1') class="text-purple-700 focus:ring-purple-700"> Show open issues</label>
                        <label class="inline-flex items-center gap-2"><input type="radio" name="show_issues" value="0" @checked($show === '0') class="text-purple-700 focus:ring-purple-700"> Don't show issues from this repository</label>
                    </div>
                </fieldset>
                <div>
                    <x-lifna::label for="issue_labels-{{ $repository->id }}">Only issues with these labels</x-lifna::label>
                    <x-lifna::input id="issue_labels-{{ $repository->id }}" name="issue_labels" :value="$mine ? old('issue_labels') : implode(', ', $repository->issueLabels())" maxlength="1000" placeholder="For example Needs work, pilot" :invalid="$mine && $errors->has('issue_labels')" />
                    @if ($mine)
                        <x-lifna::field-error :messages="$errors->get('issue_labels')" />
                    @endif
                    <p class="mt-1 text-xs text-slate-500">Separate labels with commas. An issue must have all of them. Leave empty for every open issue.</p>
                </div>
                <x-lifna::button variant="secondary" size="sm" icon="lucide:check">Save</x-lifna::button>
            </form>
        @endforeach
    </x-lifna::card>
</section>
