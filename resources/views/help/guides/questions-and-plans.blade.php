<p>Every task follows the same pattern: the agent works out what's needed, asks when it's unsure, and proposes a plan. Nothing changes in your code until a person approves that plan.</p>

<h2>When the agent has questions</h2>
<p>The agent reads the repository itself before it asks anything, so its questions should be ones only your team can answer. When it has some, the task chat shows an answer card, the task shows <strong>Waiting on you</strong>, and the task appears under <strong>Waiting on you</strong> on the Overview.</p>
<ul>
    <li>Each question has a few options, with the one the agent recommends marked <strong>Recommended</strong>. Pick one, or choose <strong>Something else</strong> and type your own answer.</li>
    <li>Use <strong>Next</strong>, <strong>Back</strong> and <strong>Skip</strong> to move between questions. Questions you leave blank are left to the agent's judgement.</li>
    <li>Add anything else the agent should know in the note at the end, then choose <strong>Send answers</strong>.</li>
</ul>
<p>You can also just reply in the chat. Owners, admins and developers can chat with the agent; everyone else can follow the task.</p>

<h2>Reviewing a plan</h2>
<p>When the agent understands the task, it posts a plan in the chat, and the task shows <strong>Plan ready for review</strong>. Read it, then:</p>
<ul>
    <li><strong>Approve plan</strong> to let Pilot write the change.</li>
    <li><strong>Request changes</strong> and say what should change. The agent writes a new version of the plan.</li>
</ul>
<p>Each plan is numbered (v1, v2 and so on). Approval belongs to one version: a new plan replaces the old one, so an approval never carries over to content nobody has read.</p>

<h2>Who can approve</h2>
<p>An owner or admin chooses who can approve plans under <strong>Team → Members → Who can approve</strong>:</p>
<ul>
    @foreach (\App\Enums\OrganisationRole::approverChoices() as $choice)
        <li>{{ $choice->approverChoiceLabel() }}</li>
    @endforeach
</ul>
<p>To let one developer or reviewer approve as well, without changing the team's setting or their role, tick <strong>Plan approver</strong> next to their name on the same page. Each plan says who can approve it. Viewers can never approve.</p>

<h2>How detailed plans are</h2>
<p>Owners and admins choose under <strong>AI providers → Plan detail</strong>:</p>
<dl>
    @foreach (\App\Enums\PlanDetail::cases() as $detail)
        <div><dt>{{ $detail->label() }}</dt><dd>{{ $detail->description() }}</dd></div>
    @endforeach
</dl>
<p>More detail makes plans longer, so they take a little longer to write and use more tokens. Plans already written are not changed.</p>
