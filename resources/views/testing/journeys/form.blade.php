@php
    $J = \App\Services\Testing\Journey::class;
    $rows = function (string $name, array $blank) use ($values) {
        $given = old($name, $values[$name]);

        return [...array_values(is_array($given) ? $given : []), ...array_fill(0, \App\Http\Controllers\JourneyController::SPARE_ROWS, $blank)];
    };
    $target = old('target', $values['site'] ? $values['site'].'|'.$values['environment'] : null);
    $value = fn (string $key) => old($key, $values[$key]);
@endphp
<x-monitoring.page area="testing" width="max-w-4xl" :title="$journey ? 'Edit journey' : 'New journey'" :subtitle="$journey?->name ?? 'Describe what a person does, then check the steps.'" :breadcrumbs="[['label' => 'Testing', 'url' => route('testing.overview')], ['label' => 'Browser journeys', 'url' => route('testing.journeys')], ['label' => $journey ? 'Edit' : 'New']]">
    @unless ($journey)
        <form method="GET" action="{{ route('testing.journeys.create') }}" class="mb-8 rounded-card border border-line bg-surface p-4 shadow-surface sm:p-5" data-suggest>
            <x-lifna::label for="describe" optional>Describe it and Pilot suggests the steps</x-lifna::label>
            <x-lifna::textarea id="describe" name="describe" rows="2" maxlength="500" placeholder="For example: a customer buys a mug and pays with the test card">{{ $describe }}</x-lifna::textarea>
            <div class="mt-3 flex flex-wrap items-center gap-3"><x-lifna::button variant="secondary" size="sm" icon="lucide:sparkles">Suggest steps</x-lifna::button><span class="text-xs text-fg-muted">In this demonstration Pilot picks from prepared examples. Nothing is sent to an AI provider.</span></div>
            @if ($describe !== '')<p role="status" class="mt-3 text-sm text-fg">{{ $suggested ? 'A first draft is below. Check every step, because it hasn\'t been run.' : 'No prepared example fits that. Try words such as checkout, sign in, search, bid or contact, or write the steps yourself.' }}</p>@endif
        </form>
    @endunless
    @if ($journey?->isApproved())<x-lifna::alert tone="info" class="mb-6" :live="false">This journey is approved. Saving a change means someone must read and approve it again before it runs.</x-lifna::alert>@endif
    @if ($errors->any())<x-lifna::alert tone="danger" class="mb-6" title="Check the journey"><ul class="list-disc pl-4">@foreach (array_unique($errors->all()) as $message)<li>{{ $message }}</li>@endforeach</ul></x-lifna::alert>@endif

    <form method="POST" action="{{ $journey ? route('testing.journeys.update', $journey->key) : route('testing.journeys.store') }}" class="space-y-8" data-journey-form>
        @csrf @if ($journey) @method('PUT') @endif
        <section class="space-y-4" aria-labelledby="what"><h2 id="what" class="text-sm font-semibold text-fg">What it covers</h2>
            <div><x-lifna::label for="name">Name</x-lifna::label><x-lifna::input id="name" name="name" :value="$value('name')" maxlength="120" required :invalid="$errors->has('name')" /></div>
            <div><x-lifna::label for="description" optional>What it proves</x-lifna::label><x-lifna::textarea id="description" name="description" rows="2" maxlength="500">{{ $value('description') }}</x-lifna::textarea></div>
            <div class="grid gap-4 sm:grid-cols-2">
                <div><x-lifna::label for="target">Website and environment</x-lifna::label><x-lifna::select id="target" name="target" required :invalid="$errors->has('target')"><option value="">Choose one</option>@foreach ($sites as $site)<optgroup label="{{ $site->name }}">@foreach ($site->environments as $environment)<option value="{{ $site->key }}|{{ $environment }}" @selected($target === $site->key.'|'.$environment)>{{ $site->name }}: {{ $environment }}</option>@endforeach</optgroup>@endforeach</x-lifna::select></div>
                <div><x-lifna::label for="path">Starts at</x-lifna::label><x-lifna::input id="path" name="path" :value="$value('path')" maxlength="300" required class="font-mono" hint="A page on that website, such as /shop." :invalid="$errors->has('path')" /></div>
                <div><x-lifna::label for="account">Does it sign in?</x-lifna::label><x-lifna::select id="account" name="account" hint="Pilot never shows or stores the password here.">@foreach ($J::ACCOUNTS as $key => $label)<option value="{{ $key }}" @selected($value('account') === $key)>{{ $label }}</option>@endforeach</x-lifna::select></div>
                <div class="sm:pt-6"><input type="hidden" name="changes_data" value="0"><x-lifna::checkbox id="changes_data" name="changes_data" value="1" :checked="(bool) $value('changes_data')" label="It changes something" description="Such as placing an order, a bid or a message. These never run on Production." /></div>
            </div>
        </section>
        @foreach (['steps' => ['Steps', 'Use the words people see on the page. Empty rows are ignored.', 'action', $J::ACTIONS, ['action' => 'click', 'target' => '', 'value' => '']], 'checks' => ['Then check', 'At least one, so the journey can fail.', 'kind', $J::CHECKS, ['kind' => 'text', 'value' => '']]] as $list => [$title, $help, $pick, $choices, $blank])
            <fieldset data-rows="{{ $list }}"><legend class="text-sm font-semibold text-fg">{{ $title }}</legend><p class="mb-2 text-sm text-fg-muted">{{ $help }}</p>
                <ol class="space-y-2" data-row-list>@foreach ($rows($list, $blank) as $i => $row)
                    <li class="flex flex-wrap items-center gap-2 rounded-card border border-line bg-surface p-2 sm:flex-nowrap" data-row>
                        <div class="w-full sm:w-44 sm:flex-shrink-0"><x-lifna::select :name="$list.'['.$i.']['.$pick.']'" aria-label="{{ $list === 'steps' ? 'Action' : 'Check' }} {{ $i + 1 }}">@foreach ($choices as $key => $label)<option value="{{ $key }}" @selected(($row[$pick] ?? null) === $key)>{{ $label }}</option>@endforeach</x-lifna::select></div>
                        @if ($list === 'steps')<div class="min-w-0 flex-[1_1_100%] sm:flex-1"><x-lifna::input :name="'steps['.$i.'][target]'" :value="$row['target'] ?? ''" maxlength="200" aria-label="Button, field or page for step {{ $i + 1 }}" placeholder="Button, field or page" :invalid="$errors->has('steps.'.$i.'.target')" /></div>@endif
                        <div class="min-w-0 flex-1"><x-lifna::input :name="$list.'['.$i.'][value]'" :value="$row['value'] ?? ''" maxlength="200" :placeholder="$list === 'steps' ? 'Text or choice, if any' : 'Text, address or button'" aria-label="{{ $list === 'steps' ? 'Text or choice for step' : 'What to look for in check' }} {{ $i + 1 }}" /></div>
                        <x-lifna::button type="button" variant="ghost" icon="lucide:x" :label="'Remove '.($list === 'steps' ? 'step ' : 'check ').($i + 1)" data-remove-row hidden />
                    </li>@endforeach</ol>
                <x-lifna::button type="button" size="sm" variant="secondary" icon="lucide:plus" class="mt-2" data-add-row hidden>{{ $list === 'steps' ? 'Add a step' : 'Add a check' }}</x-lifna::button><p class="sr-only" role="status" data-row-status></p>
            </fieldset>
        @endforeach
        <section aria-labelledby="when"><h2 id="when" class="mb-4 text-sm font-semibold text-fg">How and when it runs</h2>
            <div class="grid gap-4 sm:grid-cols-2">
                @foreach (['browser' => ['Browser', $J::BROWSERS], 'viewport' => ['Screen', $J::VIEWPORTS], 'schedule' => ['Schedule', $J::SCHEDULES], 'notify' => ['Notify people about', \App\Services\Monitoring\Capabilities::NOTIFY]] as $field => [$label, $options])<div><x-lifna::label :for="$field">{{ $label }}</x-lifna::label><x-lifna::select :id="$field" :name="$field">@foreach ($options as $key => $text)<option value="{{ $key }}" @selected($value($field) === $key)>{{ $text }}</option>@endforeach</x-lifna::select></div>@endforeach
                <div><x-lifna::label for="timeout">Give up after (seconds)</x-lifna::label><x-lifna::input id="timeout" name="timeout" type="number" min="10" max="300" :value="$value('timeout')" /></div>
                <div class="sm:pt-5"><input type="hidden" name="on_deployment" value="0"><input type="hidden" name="on_pull_request" value="0"><x-lifna::checkbox name="on_deployment" value="1" :checked="(bool) $value('on_deployment')" label="After each deployment" /><x-lifna::checkbox name="on_pull_request" value="1" :checked="(bool) $value('on_pull_request')" label="On pull requests" /></div>
            </div></section>
        <div class="flex flex-wrap items-center gap-3 border-t border-line pt-5"><x-lifna::button>Save and read the test</x-lifna::button><x-lifna::button variant="ghost" :href="$journey ? route('testing.journeys.show', $journey->key) : route('testing.journeys')">Cancel</x-lifna::button></div>
    </form>
</x-monitoring.page>
