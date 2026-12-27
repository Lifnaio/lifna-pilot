<p>Pilot uses your team's own Claude API key, so Anthropic bills your team directly. Pilot shows an estimate of what each task costs, so there are no surprises.</p>

<h2>What a task costs</h2>
<p>In Task details, <strong>AI spend</strong> shows the estimated AI spend, split by stage, with the number of calls and tokens for each. Pilot caches the repository between replies, so follow-up messages cost much less than the first one. The card shows how much of the prompt came from the cache.</p>
<p>While planning, the agent can send helpers to explore the repository in parallel. They run on a cheaper model (Claude Haiku 5.5 by default) and appear on the card as <strong>Exploring the code</strong>. Their tokens count towards the task's limit and the team's budget like any other call.</p>
<p>Each reply and each task has a cap on tokens, so a long chat can't run up a surprise bill.</p>

<h2>Usage and spend report</h2>
<p>Owners and admins can open <strong>Settings</strong>, <strong>Usage and spend</strong>. It shows estimated spend, tokens and agent replies over a period you choose, with a daily chart and breakdowns by repository, team member and model, plus the most expensive tasks. The Overview also shows this month's spend.</p>
<p>Figures are estimates from the token counts the AI provider returns. A gap in the chart means the provider didn't report a cost, which isn't the same as spending nothing. The Claude Console is your actual bill.</p>

<h2>Monthly budget</h2>
<p>On the same page, set a <strong>Budget per month</strong> in {{ \App\Services\Reports\AiCurrency::name() }}. When spend passes it, Pilot shows a warning. Tick <strong>Pause the agent when the budget is reached</strong> to stop new replies and builds until next month or until the budget is raised. Work already running finishes.</p>

<h2>Spend less</h2>
<ul>
    <li><strong>Plan overnight at half price.</strong> The first reply goes through Anthropic's batch service, usually within a few hours. See <a href="{{ route('help.show', 'pick-up-tickets') }}">Pick up tickets</a>.</li>
    <li><strong>Choose a cheaper model.</strong> Under <strong>Settings</strong>, <strong>AI providers</strong>, <strong>Chat model</strong>, owners and admins can choose between:
        <ul>
            @foreach (config('pilot.ai.chat_models') as $label)
                <li>{{ $label }}</li>
            @endforeach
        </ul>
        Anyone who can start tasks can also choose a model for one task, from the menu under its chat box.
    </li>
    <li><strong>Write briefer plans.</strong> A brief plan detail setting uses fewer tokens. See <a href="{{ route('help.show', 'questions-and-plans') }}">Answer questions and approve plans</a>.</li>
</ul>
