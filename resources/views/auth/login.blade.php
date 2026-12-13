<x-layouts.guest title="Sign in">
    <x-lifna::card>
        <h1 class="text-xl font-semibold text-slate-900">Sign in</h1>
        <p class="mt-1 text-sm text-slate-500">Welcome back to Lifna Pilot.</p>

        @if (session('status'))
            <x-lifna::alert tone="success" class="mt-4">{{ session('status') }}</x-lifna::alert>
        @endif

        <form method="POST" action="{{ route('login') }}" class="mt-6 space-y-4">
            @csrf
            <div>
                <x-lifna::label for="email">Email</x-lifna::label>
                <x-lifna::input id="email" name="email" type="email" :value="old('email')" required autofocus autocomplete="username" :invalid="$errors->has('email')" />
                <x-lifna::field-error :messages="$errors->get('email')" />
            </div>
            <div>
                <div class="flex items-center justify-between">
                    <x-lifna::label for="password">Password</x-lifna::label>
                    <a href="{{ route('password.request') }}" class="mb-1 text-sm font-medium text-purple-700 hover:text-purple-800">Forgot password?</a>
                </div>
                <x-lifna::input id="password" name="password" type="password" required autocomplete="current-password" :invalid="$errors->has('password')" />
                <x-lifna::field-error :messages="$errors->get('password')" />
            </div>
            <label class="flex items-center gap-2 text-sm text-slate-600">
                <input type="checkbox" name="remember" class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                Keep me signed in
            </label>
            <x-lifna::button class="w-full">Sign in</x-lifna::button>
        </form>

        @if (\App\Http\Controllers\GitHubSignInController::enabled())
            <div class="my-5 flex items-center gap-3 text-xs text-slate-400"><span class="h-px flex-1 bg-slate-200"></span>or<span class="h-px flex-1 bg-slate-200"></span></div>
            <form method="POST" action="{{ route('login.github') }}" data-github-sign-in>
                @csrf
                <x-lifna::button variant="secondary" class="w-full" icon="lucide:log-in">Sign in with GitHub</x-lifna::button>
            </form>
            <x-lifna::field-error :messages="$errors->get('github')" />
            <p class="mt-2 text-xs text-slate-500">Works once you've linked GitHub under Your account.</p>
        @endif
    </x-lifna::card>

    @if (Route::has('register'))
        <p class="mt-6 text-center text-sm text-slate-600">
            New to Pilot? <a href="{{ route('register') }}" class="font-medium text-purple-700 hover:text-purple-800">Create an account</a>
        </p>
    @endif
</x-layouts.guest>
