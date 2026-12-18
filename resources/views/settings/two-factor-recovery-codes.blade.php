<x-layouts.app title="Recovery codes">
    <x-lifna::page-header title="Save your recovery codes" subtitle="If you lose your phone, each code lets you sign in once. This is the only time they are shown."
        icon="lucide:life-buoy" />

    <div class="max-w-2xl space-y-4">
        <x-lifna::card title="Recovery codes" subtitle="Store them in your password manager or somewhere safe offline." tone="warning">
            <ul class="grid grid-cols-2 gap-2 rounded-xl bg-slate-50 p-4 font-mono text-sm text-slate-900" data-recovery-codes>
                @foreach ($codes as $code)
                    <li>{{ $code }}</li>
                @endforeach
            </ul>

            <div class="mt-4 flex flex-wrap items-center justify-end gap-3">
                <x-lifna::button type="button" variant="secondary" icon="lucide:copy" :data-copy="implode(PHP_EOL, $codes)"><span data-copy-label>Copy codes</span></x-lifna::button>
                <x-lifna::button :href="route('settings.two-factor.continue')" icon="lucide:check" iconRight="lucide:arrow-right">I've saved them</x-lifna::button>
            </div>
        </x-lifna::card>
    </div>
</x-layouts.app>
