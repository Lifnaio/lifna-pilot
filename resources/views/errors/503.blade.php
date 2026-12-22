<x-error-page code="503" icon="lucide:wrench" title="Pilot is being updated"
    description="It will be back in a few minutes. Work in progress is safe: tasks pick up where they stopped.">
    <x-slot:actions>
        <x-lifna::button :href="url('/dashboard')" size="sm">Try again</x-lifna::button>
    </x-slot:actions>
</x-error-page>
