<x-settings-page current="ai" title="AI providers" :subtitle="$organisation->name">

    <div class="space-y-6">
        <x-lifna::card :level="2" title="Claude (Anthropic)" subtitle="Pilot uses this key for planning and implementing tasks in this organisation.">
            <x-slot:actions><x-lifna::brand-logo :brand="'claude'" size="lg" /></x-slot:actions>
            @if ($anthropic)
                <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                    <span aria-hidden="true" class="inline-flex"><x-lifna::status-dot tone="success" :pulse="false" /></span>
                    <div class="min-w-0 flex-[1_1_12rem] text-sm">
                        <p class="font-medium text-fg">Connected · key ending <span class="font-mono">{{ $anthropic->key_hint }}</span></p>
                        <p class="text-fg-muted">Verified {{ $anthropic->verified_at?->diffForHumans() }}</p>
                    </div>
                    <form method="POST" action="{{ route('settings.ai.destroy') }}" data-confirm="Remove this key? Pilot can't plan or build anything until someone adds another.">
                        @csrf
                        @method('DELETE')
                        <x-lifna::button variant="ghost" size="sm" icon="lucide:trash-2">Remove</x-lifna::button>
                    </form>
                </div>
                {{-- The key box stays folded, so nobody types over a working key by accident. A refused key opens it again. --}}
                <x-lifna::disclosure id="replace-key" title="Replace key" class="mt-4" :open="$errors->has('api_key')">
                    <div class="p-4 sm:p-5">@include('settings.partials.claude-key', ['label' => 'New API key', 'button' => 'Replace key'])</div>
                </x-lifna::disclosure>
            @else
                @include('settings.partials.claude-key', ['label' => 'API key', 'button' => 'Save and verify'])
            @endif
        </x-lifna::card>

        @if ($anthropic)
            <x-lifna::card :level="2" title="Chat model" subtitle="Used when the agent replies in a task chat. Short jobs, such as naming tasks, always use Claude Haiku 5.5.">
                <form method="POST" action="{{ route('settings.ai.model') }}" class="space-y-4">
                    @csrf
                    @method('PUT')
                    <fieldset class="space-y-2">
                        <legend class="sr-only">Chat model</legend>
                        @foreach (config('pilot.ai.chat_models') as $value => $label)
                            @php([$model, $about] = \App\Services\AI\ModelName::parts($label))
                            <x-lifna::choice-card name="chat_model" :value="$value" :label="$model" :description="$about" :checked="$anthropic->chatModel() === $value" />
                        @endforeach
                    </fieldset>
                    <x-lifna::field-error :messages="$errors->get('chat_model')" />
                    <p class="text-xs text-fg-muted">Pilot caches the repository context between replies, so follow-up messages cost much less than the first. Each reply is capped at {{ number_format(config('pilot.ai.max_reply_tokens')) }} output tokens and each task by the task token limit below.</p>
                    <p class="text-xs text-fg-muted">Claude Opus 5.6 and Claude Fable 5.2 only work if your Anthropic account keeps data for 30 days. If yours has a zero data retention agreement, choose Claude Opus 5.5 or Claude Sonnet 5.6.</p>
                    <x-lifna::button variant="secondary" icon="lucide:check">Save model</x-lifna::button>
                </form>
            </x-lifna::card>
        @endif

        <x-lifna::card :level="2" title="Plan detail" subtitle="How much the agent puts into the plans it asks your team to approve. Applies to new plans in every repository in this organisation.">
            <form method="POST" action="{{ route('settings.ai.plan-detail') }}" class="space-y-4">
                @csrf
                @method('PUT')
                <fieldset class="space-y-2">
                    <legend class="sr-only">Plan detail</legend>
                    @foreach (\App\Enums\PlanDetail::cases() as $detail)
                        <x-lifna::choice-card name="plan_detail" :value="$detail->value" :label="$detail->label()" :description="$detail->description()" :checked="$organisation->planDetail() === $detail" />
                    @endforeach
                </fieldset>
                <x-lifna::field-error :messages="$errors->get('plan_detail')" />
                <p class="text-xs text-fg-muted">More detail makes plans longer, so they take a little longer to write and use more tokens. Plans already written are not changed.</p>
                <x-lifna::button variant="secondary" icon="lucide:check">Save plan detail</x-lifna::button>
            </form>
        </x-lifna::card>
        @php($defaultLimit = (int) config('pilot.ai.task_token_limit'))
        <x-lifna::card :level="2" title="Task token limit" subtitle="The most tokens one task can use, across all its replies, plans and helpers, before the agent stops. Applies to every task in this organisation, including ones already running.">
            <form method="POST" action="{{ route('settings.ai.task-token-limit') }}" class="space-y-4">
                @csrf
                @method('PUT')
                <div>
                    <x-lifna::label for="task_token_limit">Tokens per task</x-lifna::label>
                    <x-lifna::input id="task_token_limit" name="task_token_limit" type="number" inputmode="numeric" min="{{ \App\Http\Controllers\AiSettingsController::MIN_TASK_TOKENS }}" max="{{ \App\Http\Controllers\AiSettingsController::MAX_TASK_TOKENS }}" step="1" :value="old('task_token_limit', $organisation->task_token_limit)" placeholder="{{ $defaultLimit > 0 ? $defaultLimit : 'No limit' }}" :invalid="$errors->has('task_token_limit')" />
                    <x-lifna::field-error :messages="$errors->get('task_token_limit')" />
                    <p class="mt-1 text-xs text-fg-muted">Leave empty to use this installation's default ({{ $defaultLimit > 0 ? number_format($defaultLimit).' tokens' : 'no limit' }}). Use between {{ number_format(\App\Http\Controllers\AiSettingsController::MIN_TASK_TOKENS) }} and {{ number_format(\App\Http\Controllers\AiSettingsController::MAX_TASK_TOKENS) }}. Cached group context counts towards it, but costs much less than new text. When a task reaches its limit, raise it here and press Try again in the task to carry on.</p>
                </div>
                <x-lifna::button variant="secondary" icon="lucide:check">Save limit</x-lifna::button>
            </form>
        </x-lifna::card>
    </div>
</x-settings-page>
