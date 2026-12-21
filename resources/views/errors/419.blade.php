<x-error-page code="419" icon="lucide:timer-reset" title="This page expired"
    description="For your security, a form stops working after a while or once you sign out. Go back, reload the page and try again. Anything you typed may need entering again.">
    <x-slot:actions>
        <x-lifna::button :href="url('/login')" size="sm">Sign in</x-lifna::button>
        <x-lifna::button :href="url('/dashboard')" variant="secondary" size="sm">Go to Pilot</x-lifna::button>
    </x-slot:actions>
</x-error-page>
