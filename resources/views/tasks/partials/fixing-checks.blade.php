{{-- Pilot has started on the failed checks but has no plan yet. Once it has, the building card takes over. --}}
<section aria-labelledby="fixing-{{ $message->id }}" class="rounded-card border border-line bg-surface p-4" data-fixing-checks>
    <h2 id="fixing-{{ $message->id }}" class="mb-3 text-sm font-semibold text-fg">Fixing the failed checks</h2>
    <x-task.steps :detail="$message->body" :steps="[
        ['label' => 'Find out why they failed', 'state' => 'current'],
        ...($checkFixPushes
            ? [['label' => 'Write the fix', 'state' => 'pending'], ['label' => 'Add it to the pull request', 'state' => 'pending']]
            : [['label' => 'Write a plan for someone to approve', 'state' => 'pending']]),
    ]" />
    @include('tasks.partials.gone-quiet')
</section>
