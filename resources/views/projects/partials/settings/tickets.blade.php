@php
    $showing = $repositories->filter(fn ($r) => $r->show_issues);
    $labelled = $showing->filter(fn ($r) => $r->issueLabels() !== []);
    $ticketsSummary = 'Issues from '.$showing->count().' of '.$repositories->count().' '.\Illuminate\Support\Str::plural('repository', $repositories->count()).($labelled->isNotEmpty() ? ' · '.$labelled->count().' filtered by label' : '');
@endphp
<x-ui.disclosure id="tickets" :level="2" :framed="false" title="Issues" :summary="$ticketsSummary" :open="str_starts_with((string) old('form'), 'tickets-')" data-defaults-section="tickets">
    <div class="space-y-4 bg-canvas/60 px-4 py-4 sm:px-5">
        <p class="text-sm text-fg-muted">Which GitHub and GitLab issues appear on the Tickets tab to pick up.</p>

    <x-lifna::card padding="p-0" data-ticket-settings>
        @foreach ($repositories as $repository)
            @php($mine = old('form') === 'tickets-'.$repository->id)
            <form method="POST" action="{{ route('projects.repositories.tickets', [$project, $repository]) }}" class="space-y-4 border-t border-line px-5 py-5 first:border-t-0">
                @csrf
                @method('PUT')
                <input type="hidden" name="form" value="tickets-{{ $repository->id }}">
                <h3 class="flex items-center gap-2 text-sm font-semibold text-fg">
                    <iconify-icon icon="{{ $repository->isGitLab() ? 'lucide:gitlab' : 'lucide:github' }}" class="text-fg-subtle"></iconify-icon>{{ $repository->full_name }}
                </h3>
                @php($show = (string) ($mine ? old('show_issues') : (int) $repository->show_issues))
                <fieldset>
                    <legend class="sr-only">{{ $repository->providerName() }} issues</legend>
                    <div class="flex flex-wrap gap-4 text-sm text-fg-muted">
                        <label class="inline-flex items-center gap-2"><input type="radio" name="show_issues" value="1" @checked($show === '1') class="text-accent-fg focus:ring-accent"> Show open issues</label>
                        <label class="inline-flex items-center gap-2"><input type="radio" name="show_issues" value="0" @checked($show === '0') class="text-accent-fg focus:ring-accent"> Don't show issues from this repository</label>
                    </div>
                </fieldset>
                <div>
                    <x-lifna::label for="issue_labels-{{ $repository->id }}">Only issues with these labels</x-lifna::label>
                    <x-lifna::input id="issue_labels-{{ $repository->id }}" name="issue_labels" :value="$mine ? old('issue_labels') : implode(', ', $repository->issueLabels())" maxlength="1000" placeholder="For example Needs work, pilot" :invalid="$mine && $errors->has('issue_labels')" />
                    @if ($mine)
                        <x-lifna::field-error :messages="$errors->get('issue_labels')" />
                    @endif
                    <p class="mt-1 text-xs text-fg-muted">Separate labels with commas. An issue must have all of them. Leave empty for every open issue.</p>
                </div>
                <x-lifna::button variant="secondary" size="sm" icon="lucide:check">Save</x-lifna::button>
            </form>
        @endforeach
    </x-lifna::card>
    </div>
</x-ui.disclosure>
