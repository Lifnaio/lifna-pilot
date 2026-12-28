<x-layouts.app title="Set up two-factor authentication" settings="security">
    <x-lifna::page-header title="Set up two-factor authentication"
        :subtitle="$requiredBy ? $requiredBy->name.' needs a code from your phone as well as your password. Finish this step to carry on.' : (auth()->user()->isSuperAdmin() ? 'The super admin area needs a code from your phone as well as your password. Finish this step to open it.' : 'Add a code from your phone to your password, or GitHub, when you sign in.')"
        icon="lucide:shield-check" />

    <div class="max-w-2xl space-y-4">
        <x-lifna::card :level="2" title="Scan the QR code" subtitle="Use an authenticator app such as 1Password, Google Authenticator, Microsoft Authenticator or Authy.">
            <div class="flex flex-col gap-6 sm:flex-row sm:items-start">
                <div class="mx-auto shrink-0 rounded-card border border-line bg-surface p-3 sm:mx-0" data-two-factor-qr>
                    {!! $qrCode !!}
                </div>

                <div class="min-w-0 flex-1 space-y-4">
                    <div>
                        <p class="text-sm font-medium text-fg-muted">Can't scan it?</p>
                        <p class="mt-1 text-xs text-fg-muted">Enter this setup key in your app instead.</p>
                        <code class="mt-2 block select-all break-all rounded-control bg-subtle px-3 py-2 font-mono text-sm text-fg" data-two-factor-secret>{{ $secret }}</code>
                    </div>

                    <form method="POST" action="{{ route('settings.two-factor.confirm') }}" class="space-y-3">
                        @csrf
                        <div>
                            <x-lifna::label for="code">Enter the 6-digit code from the app</x-lifna::label>
                            <x-lifna::code-input id="code" required autofocus class="max-w-[14rem]" :error="$errors->get('code')" />
                        </div>
                        <div class="flex justify-end">
                            <x-lifna::button icon="lucide:shield-check">Turn on two-factor</x-lifna::button>
                        </div>
                    </form>
                </div>
            </div>
        </x-lifna::card>

        @if ($requiredBy)
            <form method="POST" action="{{ route('logout') }}" class="flex justify-end">
                @csrf
                <x-lifna::button variant="secondary" icon="lucide:log-out">Sign out</x-lifna::button>
            </form>
        @endif
    </div>
</x-layouts.app>
