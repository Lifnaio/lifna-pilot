{{-- One confirmation per repository, opened from the Repositories card and from a failure in that repository. --}}
{{-- In a box of its own, so the conversation's spacing doesn't replace the margins that centre a dialog. --}}
<div>
@foreach ($removableRepositories as $id => $removable)
    <x-lifna::confirm-modal :id="'remove-repository-'.$id" :title="'Remove '.$removable['name'].'?'" confirm-tone="warning"
        :message="$removable['consequence']" confirm-label="Remove repository" cancel-label="Keep it"
        :action="route('projects.tasks.repositories.destroy', [$project, $task, $id])" method="DELETE" />
@endforeach
</div>
