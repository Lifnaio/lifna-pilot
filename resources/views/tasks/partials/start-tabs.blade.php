{{-- The two ways to start a task. Links, so each has its own address and the back button works in an installed app. --}}
<x-lifna::tabs label="How to start" class="mb-5" data-start-tabs>
    <x-lifna::tab :href="route('tasks.new', array_filter(['repository' => $repositoryId ?? null, 'connect' => ($sources ?? null) === [] ? 1 : null]))" icon="lucide:ticket" :active="$on === 'ticket'">Pick up a ticket</x-lifna::tab>
    <x-lifna::tab :href="route('tasks.create', array_filter(['repository' => $repositoryId ?? null]))" icon="lucide:pencil" :active="$on === 'describe'">Describe a new task</x-lifna::tab>
</x-lifna::tabs>
