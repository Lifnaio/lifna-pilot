<?php

namespace App\Http\Controllers;

use App\Enums\PlanDetail;
use App\Models\AiCredential;
use App\Services\AI\AiCredentialService;
use App\Services\CurrentOrganisation;
use App\Services\Reports\Dashboard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AiSettingsController extends Controller
{
    // Below this a task can't get through its first plan; above it one task could cost hundreds of pounds.
    public const MIN_TASK_TOKENS = 100000;

    public const MAX_TASK_TOKENS = 50000000;

    public function __construct(
        private readonly CurrentOrganisation $current,
        private readonly AiCredentialService $credentials,
    ) {}

    public function show(Request $request): View
    {
        $organisation = $this->organisation($request);

        return view('settings.ai', [
            'organisation' => $organisation,
            'anthropic' => $organisation->aiCredentials()->where('provider', AiCredential::ANTHROPIC)->first(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $organisation = $this->organisation($request);

        $data = $request->validate([
            'api_key' => ['required', 'string', 'starts_with:sk-ant-', 'max:255'],
        ], [
            'api_key.starts_with' => 'Anthropic API keys start with sk-ant-.',
        ]);

        $this->credentials->saveAnthropicKey($organisation, $request->user(), trim($data['api_key']));

        // Part of the first run: back to the list, which shows what comes next.
        $next = app(Dashboard::class)->settingUp($organisation, $request->user()) ? 'dashboard' : 'settings.ai';

        return redirect()->route($next)->with('status', 'Claude API key saved and verified.');
    }

    public function updateModel(Request $request): RedirectResponse
    {
        $organisation = $this->organisation($request);
        $credential = $organisation->aiCredentials()->where('provider', AiCredential::ANTHROPIC)->firstOrFail();

        $data = $request->validate([
            'chat_model' => ['required', 'string', Rule::in(array_keys(config('pilot.ai.chat_models')))],
        ]);

        $this->credentials->setChatModel($credential, $request->user(), $data['chat_model']);

        return redirect()->route('settings.ai')->with('status', 'Chat model updated.');
    }

    public function updatePlanDetail(Request $request): RedirectResponse
    {
        $organisation = $this->organisation($request);

        $data = $request->validate([
            'plan_detail' => ['required', Rule::enum(PlanDetail::class)],
        ]);

        $this->credentials->setPlanDetail($organisation, $request->user(), PlanDetail::from($data['plan_detail']));

        return redirect()->route('settings.ai')->with('status', 'Plan detail updated.');
    }

    public function updateTaskTokenLimit(Request $request): RedirectResponse
    {
        $organisation = $this->organisation($request);

        $data = $request->validate([
            'task_token_limit' => ['nullable', 'integer', 'min:'.self::MIN_TASK_TOKENS, 'max:'.self::MAX_TASK_TOKENS],
        ], [
            'task_token_limit.min' => 'Use at least '.number_format(self::MIN_TASK_TOKENS).' tokens, or leave it empty for the default.',
            'task_token_limit.max' => 'Use at most '.number_format(self::MAX_TASK_TOKENS).' tokens.',
        ]);

        $limit = isset($data['task_token_limit']) ? (int) $data['task_token_limit'] : null;
        $this->credentials->setTaskTokenLimit($organisation, $request->user(), $limit);

        return redirect()->route('settings.ai')->with('status', 'Task token limit updated.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $organisation = $this->organisation($request);
        $credential = $organisation->aiCredentials()->where('provider', AiCredential::ANTHROPIC)->firstOrFail();

        $this->credentials->remove($credential, $request->user());

        return redirect()->route('settings.ai')->with('status', 'Claude API key removed.');
    }

    private function organisation(Request $request)
    {
        $organisation = $this->current->for($request->user());
        abort_unless($organisation, 404);
        $this->authorize('manageIntegrations', $organisation);

        return $organisation;
    }
}
