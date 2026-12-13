<x-layouts.app title="AI providers">
    <x-lifna::page-header title="AI providers" :subtitle="$organisation->name" icon="lucide:bot" />

    <div class="max-w-2xl space-y-6">
        <x-lifna::card title="Claude (Anthropic)" subtitle="Pilot uses this key for planning and implementing tasks in this organisation.">
            @if ($anthropic)
                <div class="flex items-center gap-3 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3">
                    <x-lifna::status-dot tone="success" />
                    <div class="min-w-0 flex-1 text-sm">
                        <p class="font-medium text-emerald-900">Connected · key ending <span class="font-mono">{{ $anthropic->key_hint }}</span></p>
                        <p class="text-emerald-800">Verified {{ $anthropic->verified_at?->diffForHumans() }}</p>
                    </div>
                    <form method="POST" action="{{ route('settings.ai.destroy') }}">
                        @csrf
                        @method('DELETE')
                        <x-lifna::button variant="ghost" size="sm" icon="lucide:trash-2">Remove</x-lifna::button>
                    </form>
                </div>
            @endif

            <form method="POST" action="{{ route('settings.ai.update') }}" class="{{ $anthropic ? 'mt-5' : '' }} space-y-4">
                @csrf
                @method('PUT')
                <div>
                    <x-lifna::label for="api_key">{{ $anthropic ? 'Replace key' : 'API key' }}</x-lifna::label>
                    <x-lifna::input id="api_key" name="api_key" type="password" required autocomplete="off" spellcheck="false" placeholder="sk-ant-…" :invalid="$errors->has('api_key')" />
                    <x-lifna::field-error :messages="$errors->get('api_key')" />
                    <p class="mt-1 text-xs text-slate-500">Create a key in the Claude Console under API keys. Pilot checks it with Anthropic, stores it encrypted, and never shows it again. It is never sent to the machines that run code.</p>
                </div>
                <x-lifna::button icon="lucide:key-round">{{ $anthropic ? 'Replace key' : 'Save and verify' }}</x-lifna::button>
            </form>
        </x-lifna::card>

        @if ($anthropic)
            <x-lifna::card title="Chat model" subtitle="Used when the agent replies in a task chat. Short jobs, such as naming tasks, always use Claude Haiku 5.5.">
                <form method="POST" action="{{ route('settings.ai.model') }}" class="space-y-4">
                    @csrf
                    @method('PUT')
                    <fieldset class="space-y-2">
                        <legend class="sr-only">Chat model</legend>
                        @foreach (config('pilot.ai.chat_models') as $value => $label)
                            <label class="flex cursor-pointer items-center gap-3 rounded-lg border border-slate-200 px-4 py-3 text-sm hover:border-purple-200 has-[:checked]:border-purple-300 has-[:checked]:bg-purple-50">
                                <input type="radio" name="chat_model" value="{{ $value }}" @checked($anthropic->chatModel() === $value) class="text-purple-700 focus:ring-purple-700">
                                <span class="text-slate-800">{{ $label }}</span>
                            </label>
                        @endforeach
                    </fieldset>
                    <x-lifna::field-error :messages="$errors->get('chat_model')" />
                    <p class="text-xs text-slate-500">Pilot caches the project and repository context between replies, so follow-up messages cost much less than the first. Each reply is capped at {{ number_format(config('pilot.ai.max_reply_tokens')) }} output tokens and each task at {{ number_format(config('pilot.ai.task_token_limit')) }} tokens.</p>
                    <x-lifna::button variant="secondary" icon="lucide:check">Save model</x-lifna::button>
                </form>
            </x-lifna::card>
        @endif

        <x-lifna::card title="Plan detail" subtitle="How much the agent puts into the plans it asks your team to approve. Applies to new plans in every project in this organisation.">
            <form method="POST" action="{{ route('settings.ai.plan-detail') }}" class="space-y-4">
                @csrf
                @method('PUT')
                <fieldset class="space-y-2">
                    <legend class="sr-only">Plan detail</legend>
                    @foreach (\App\Enums\PlanDetail::cases() as $detail)
                        <label class="flex cursor-pointer items-start gap-3 rounded-lg border border-slate-200 px-4 py-3 text-sm hover:border-purple-200 has-[:checked]:border-purple-300 has-[:checked]:bg-purple-50">
                            <input type="radio" name="plan_detail" value="{{ $detail->value }}" @checked($organisation->planDetail() === $detail) class="mt-0.5 text-purple-700 focus:ring-purple-700">
                            <span>
                                <span class="block font-medium text-slate-800">{{ $detail->label() }}</span>
                                <span class="block text-slate-600">{{ $detail->description() }}</span>
                            </span>
                        </label>
                    @endforeach
                </fieldset>
                <x-lifna::field-error :messages="$errors->get('plan_detail')" />
                <p class="text-xs text-slate-500">More detail makes plans longer, so they take a little longer to write and use more tokens. Plans already written are not changed.</p>
                <x-lifna::button variant="secondary" icon="lucide:check">Save plan detail</x-lifna::button>
            </form>
        </x-lifna::card>
    </div>
</x-layouts.app>
