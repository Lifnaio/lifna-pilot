<p>A workflow can ask for testing before a change is merged, after it, or not at all. When it does, a task isn't finished until someone records a pass. The task keeps the workflow it started with, even if someone changes that workflow later.</p>

<h2>When testing starts</h2>
<p>Before merging, testing is offered once the pull request is open and its checks have passed. It waits while checks are running or failing, while there are merge conflicts to resolve, and while a reviewer has asked for changes, because another commit is on its way. After merging, it is offered as soon as every pull request on the task is merged.</p>

<h2>Ask someone to test</h2>
<p>On the task, <strong>Test it on the preview</strong> shows where to test and the steps from the approved plan. Choose <strong>Delegate testing</strong> to ask a teammate, or <strong>I'll test it myself</strong>. A tester must be able to sign off testing and open every repository on the task. Owners, admins and anyone who approves plans can sign off testing. To let a developer or reviewer test without approving plans, an owner or admin turns on <strong>Signs off testing</strong> for them under <strong>Settings</strong>, <strong>Members</strong>. People who can't are listed with the reason. The tester gets an email and the task moves to their <strong>Needs you</strong> list.</p>
<p>If the task came from Jira and you can approve plans, two boxes start ticked: post the testing notes to the ticket, and assign the ticket to the tester. The notes go first. If Pilot can't tell which Jira account is the tester's, or Jira refuses, the conversation says so and the tester still has the task in Pilot. It never goes by name. You can choose their Jira account in the task, and Pilot remembers it for your team.</p>
<p>When there's no preview yet, the task says so and lists the branch to check out for each repository instead.</p>

<h2>Record a pass or a fail</h2>
<p>Tick off each test step as you do it. The ones you tick are shown with your result. You don't have to tick them all to record it.</p>
<ul>
    <li><strong>Record a pass</strong> when the change does what it should. A note is optional, and is shown with the result.</li>
    <li><strong>Record a fail</strong> with a note saying what went wrong. The note goes to Pilot, which works out a fix.</li>
</ul>
<p>The result belongs to the commit that was tested. If another commit is added, the change needs testing again.</p>
<p>The result stands out in the conversation and in Task details for as long as it covers the latest commit. If the task came from Jira, <strong>Post the result to the ticket</strong> starts ticked: it adds a comment saying whether testing passed, with the steps you ticked and your note. Untick it to keep the result in Pilot. The ticket's status isn't changed.</p>

<h2>Merging</h2>
<p>Pilot never merges. Once testing has passed and a reviewer has approved the pull request, the task says it's ready, and a person merges it on GitHub or GitLab. If someone merges before the required testing has passed, the task stays open until a pass is recorded.</p>
