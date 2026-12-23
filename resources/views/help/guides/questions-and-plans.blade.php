<p>Every task follows the same pattern: the agent works out what's needed, asks when it's unsure, and proposes a plan. Nothing changes in your code until a person approves that plan.</p>

<h2>When the agent has questions</h2>
<p>The agent reads the repository itself before it asks anything, so its questions should be ones only your team can answer. When it has some, the task chat shows an answer card, and the task appears under <strong>Needs you</strong> in the sidebar and on the Overview.</p>
<ul>
    <li>Each question has a few options, with the one the agent recommends marked <strong>Recommended</strong>. Pick one, or choose <strong>Something else</strong> and type your own answer.</li>
    <li>Use <strong>Next</strong>, <strong>Back</strong> and <strong>Skip</strong> to move between questions. Questions you leave blank are left to the agent's judgement.</li>
    <li>Add anything else the agent should know in the note at the end, then choose <strong>Send answers</strong>.</li>
</ul>
<p>You can also just reply in the chat. Owners, admins and developers can chat with the agent; everyone else can follow the task.</p>

<h2>Reviewing a plan</h2>
<p>When the agent understands the task, it posts a plan in the chat, and the task moves to <strong>Needs you</strong>. Read it, then:</p>
<ul>
    <li><strong>Approve plan</strong> to let Pilot write the change.</li>
    <li><strong>Request changes</strong> and say what should change. The agent writes a new version of the plan.</li>
    <li><strong>Reject plan</strong> when no code change is needed. On a Jira task, Pilot can draft a comment for the ticket instead: read it, edit it and choose <strong>Post to Jira</strong>, and the task is done. You can also finish without a comment. Rejecting a follow-up plan leaves the open pull request as it is.</li>
    <li><strong>Ask someone to review</strong> to hand the plan to a teammate who can approve it. Only people who can open every repository on the task are offered.</li>
</ul>
<p>Each plan is numbered (v1, v2 and so on). Approval belongs to one version: a new plan replaces the old one, so an approval never carries over to content nobody has read. Earlier versions stay readable from the version switcher on the plan. If you change your mind about a finished task, write in its chat and ask for a new plan.</p>

<h2>Who can approve</h2>
<p>Owners and admins can always approve. They choose which developers and reviewers can approve as well with <strong>Approves plans</strong> under <strong>Settings</strong>, <strong>Members</strong>, one person at a time, so one developer can approve while others can't. Each plan says who can approve it. Viewers can never approve.</p>

<h2>How detailed plans are</h2>
<p>Owners and admins choose <strong>Plan detail</strong> under <strong>Settings</strong>, <strong>AI providers</strong>:</p>
<dl>
    @foreach (\App\Enums\PlanDetail::cases() as $detail)
        <div><dt>{{ $detail->label() }}</dt><dd>{{ $detail->description() }}</dd></div>
    @endforeach
</dl>
<p>More detail makes plans longer, so they take a little longer to write and use more tokens. Plans already written are not changed.</p>
