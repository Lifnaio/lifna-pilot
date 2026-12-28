<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\GitLabConnection;
use App\Models\JiraConnection;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\Project;
use App\Models\SupportRequest;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;
use App\Notifications\PersonalDataExportNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

function gdprAdmin(): User
{
    $admin = User::factory()->create(['name' => 'Chris']);
    $admin->forceFill(['super_admin_at' => now(), 'two_factor_secret' => 'set', 'two_factor_confirmed_at' => now()])->save();

    return $admin;
}

/** Sam: a personal workspace, a developer in Acme, and some work there. */
function gdprPerson(): array
{
    $sam = User::factory()->create(['name' => 'Sam Patel', 'email' => 'sam@example.com']);
    $sam->forceFill(['github_user_id' => 777, 'github_username' => 'sam-gh', 'github_linked_at' => now()])->save();
    $personal = Organisation::factory()->create(['name' => 'Sam Patel', 'personal' => true]);
    $personal->members()->attach($sam->id, ['role' => OrganisationRole::Owner]);

    $owner = User::factory()->create(['name' => 'Olive Owner']);
    $acme = Organisation::factory()->create(['name' => 'Acme Agency']);
    $acme->members()->attach($owner->id, ['role' => OrganisationRole::Owner]);
    $acme->members()->attach($sam->id, ['role' => OrganisationRole::Developer]);

    $task = Task::factory()->for(Project::factory()->for($acme)->create(['name' => 'Shop']))->create(['title' => 'Fix the basket', 'created_by' => $sam->id]);
    $task->messages()->create(['user_id' => $sam->id, 'role' => TaskMessage::ROLE_USER, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'The basket total is wrong']);
    $task->collaborators()->attach($owner->id, ['added_by' => $sam->id]);
    $task->collaborators()->attach($sam->id, ['added_by' => $owner->id]);

    return [$sam, $acme, $personal, $task, $owner];
}

function asGdprAdmin($test, ?User $admin = null)
{
    return $test->actingAs($admin ?? gdprAdmin())->withSession(['auth.password_confirmed_at' => time()]);
}

test('only super admins can send an export or erase, and others get a 404', function () {
    [$sam, , , , $owner] = gdprPerson();

    $this->actingAs($owner)->post(route('admin.users.data-export', $sam))->assertNotFound();
    $this->actingAs($owner)->delete(route('admin.users.erase', $sam), ['confirm_email' => 'sam@example.com'])->assertNotFound();

    expect($sam->fresh()->isErased())->toBeFalse();
});

test('the export is emailed to the person with their data, never credentials, and is audited', function () {
    Notification::fake();
    [$sam, $acme] = gdprPerson();
    JiraConnection::create(['organisation_id' => $acme->id, 'user_id' => $sam->id, 'access_token' => 'jira-secret', 'refresh_token' => 'jira-refresh', 'expires_at' => now()->addHour()]);
    SupportRequest::factory()->create(['organisation_id' => $acme->id, 'user_id' => $sam->id, 'subject' => 'Billing question']);
    $admin = gdprAdmin();

    asGdprAdmin($this, $admin)->post(route('admin.users.data-export', $sam))
        ->assertRedirect(route('admin.users.show', $sam))
        ->assertSessionHas('status', 'Emailed Sam Patel a copy of their data.');

    Notification::assertSentTo($sam, PersonalDataExportNotification::class, function ($notification) use ($sam) {
        $mail = $notification->toMail($sam);
        $json = $mail->rawAttachments[0]['data'];
        $data = json_decode($json, true);

        return $mail->subject === 'Your Pilot data'
            && $data['account']['email'] === 'sam@example.com'
            && $data['account']['github_username'] === 'sam-gh'
            && collect($data['teams'])->pluck('name')->sort()->values()->all() === ['Acme Agency', 'Sam Patel']
            && $data['tasks_started'][0]['title'] === 'Fix the basket'
            && $data['chat_messages'][0]['body'] === 'The basket total is wrong'
            && $data['support_requests'][0]['subject'] === 'Billing question'
            && $data['connections']['jira'][0]['team'] === 'Acme Agency'
            && ! str_contains($json, 'jira-secret')
            && ! str_contains($json, 'password');
    });
    Notification::assertNotSentTo($admin, PersonalDataExportNotification::class);

    $event = AuditEvent::where('action', 'platform.data_export_sent')->sole();
    expect($event->actor_id)->toBe($admin->id)->and($event->organisation_id)->toBeNull();
});

test('the export leaves out other people\'s chat messages', function () {
    Notification::fake();
    [$sam, , , $task, $owner] = gdprPerson();
    $task->messages()->create(['user_id' => $owner->id, 'role' => TaskMessage::ROLE_USER, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Olive private reply']);

    asGdprAdmin($this)->post(route('admin.users.data-export', $sam));

    Notification::assertSentTo($sam, PersonalDataExportNotification::class, fn ($n) => ! str_contains($n->toMail($sam)->rawAttachments[0]['data'], 'Olive private reply'));
});

test('erasing anonymises the account, removes credentials and memberships, and keeps their team\'s work', function () {
    [$sam, $acme, $personal, $task, $owner] = gdprPerson();
    JiraConnection::create(['organisation_id' => $acme->id, 'user_id' => $sam->id, 'access_token' => 'a', 'refresh_token' => 'r', 'expires_at' => now()->addHour()]);
    GitLabConnection::create(['organisation_id' => $acme->id, 'user_id' => $sam->id, 'host' => 'gitlab.com', 'token' => 't', 'token_hint' => 'abcd', 'gitlab_user_id' => 5, 'gitlab_username' => 'sam', 'verified_at' => now()]);
    OrganisationInvitation::create(['organisation_id' => Organisation::factory()->create()->id, 'email' => 'sam@example.com', 'role' => 'developer', 'token_hash' => hash('sha256', 'x'), 'expires_at' => now()->addDay()]);
    DB::table('password_reset_tokens')->insert(['email' => 'sam@example.com', 'token' => 'x', 'created_at' => now()]);
    DB::table('sessions')->insert(['id' => 'sam-session', 'user_id' => $sam->id, 'payload' => '', 'last_activity' => time()]);
    $admin = gdprAdmin();

    asGdprAdmin($this, $admin)->delete(route('admin.users.erase', $sam), ['confirm_email' => ' SAM@example.com '])
        ->assertRedirect(route('admin.users.show', $sam))
        ->assertSessionHas('status');

    $sam->refresh();
    expect($sam->isErased())->toBeTrue()
        ->and($sam->isBlocked())->toBeTrue()
        ->and($sam->name)->toBe('Erased user')
        ->and($sam->email)->toBe("erased-{$sam->id}@erased.invalid")
        ->and($sam->hasLinkedGitHub())->toBeFalse()
        ->and($sam->github_username)->toBeNull()
        ->and($sam->organisations()->count())->toBe(0)
        ->and(JiraConnection::where('user_id', $sam->id)->exists())->toBeFalse()
        ->and(GitLabConnection::where('user_id', $sam->id)->exists())->toBeFalse()
        ->and(DB::table('task_collaborators')->where('user_id', $sam->id)->exists())->toBeFalse()
        ->and(OrganisationInvitation::where('email', 'sam@example.com')->exists())->toBeFalse()
        ->and(DB::table('password_reset_tokens')->where('email', 'sam@example.com')->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('user_id', $sam->id)->exists())->toBeFalse()
        ->and($personal->fresh()->trashed())->toBeTrue()
        ->and($acme->fresh()->trashed())->toBeFalse()
        ->and($task->fresh()->created_by)->toBe($sam->id)
        ->and($task->messages()->where('user_id', $sam->id)->value('body'))->toBe('The basket total is wrong')
        ->and($task->collaborators()->whereKey($owner->id)->exists())->toBeTrue();

    expect(AuditEvent::where('action', 'platform.user_erased')->where('actor_id', $admin->id)->where('subject_id', $sam->id)->count())->toBe(1)
        ->and($acme->auditEvents()->where('action', 'member.removed')->where('subject_id', $sam->id)->count())->toBe(1)
        ->and(User::where('email', 'sam@example.com')->exists())->toBeFalse();
});

test('an erased person can no longer sign in with their old password', function () {
    [$sam] = gdprPerson();
    $sam->forceFill(['password' => 'correct-horse'])->save();

    asGdprAdmin($this)->delete(route('admin.users.erase', $sam), ['confirm_email' => 'sam@example.com']);
    auth()->logout();

    $this->post('/login', ['email' => 'sam@example.com', 'password' => 'correct-horse'])->assertSessionHasErrors('email');
    $this->assertGuest();
});

test('erasing needs the email typed exactly', function () {
    [$sam] = gdprPerson();

    asGdprAdmin($this)->delete(route('admin.users.erase', $sam), ['confirm_email' => 'sam@example.co'])->assertSessionHasErrors('confirm_email');

    expect($sam->fresh()->isErased())->toBeFalse();
});

test('a team\'s only owner can\'t be erased while others are in it, and the page says which team', function () {
    [$sam, $acme, , , $owner] = gdprPerson();
    $acme->members()->updateExistingPivot($owner->id, ['role' => OrganisationRole::Developer]);
    $acme->members()->updateExistingPivot($sam->id, ['role' => OrganisationRole::Owner]);

    asGdprAdmin($this)->get(route('admin.users.show', $sam))->assertSee('They are the only owner of Acme Agency');
    asGdprAdmin($this)->delete(route('admin.users.erase', $sam), ['confirm_email' => 'sam@example.com'])->assertSessionHasErrors('person');

    expect($sam->fresh()->isErased())->toBeFalse();

    $acme->members()->updateExistingPivot($owner->id, ['role' => OrganisationRole::Owner]);
    asGdprAdmin($this)->delete(route('admin.users.erase', $sam), ['confirm_email' => 'sam@example.com'])->assertSessionHasNoErrors();

    expect($sam->fresh()->isErased())->toBeTrue()->and($acme->fresh()->trashed())->toBeFalse();
});

test('a team they are alone in is deleted with them', function () {
    [$sam] = gdprPerson();
    $solo = Organisation::factory()->create(['name' => 'Side Project']);
    $solo->members()->attach($sam->id, ['role' => OrganisationRole::Owner]);

    asGdprAdmin($this)->delete(route('admin.users.erase', $sam), ['confirm_email' => 'sam@example.com'])->assertSessionHasNoErrors();

    expect($solo->fresh()->trashed())->toBeTrue()
        ->and($solo->auditEvents()->where('action', 'organisation.deleted')->count())->toBe(1);
});

test('super admins, yourself and erased accounts can\'t be erased', function () {
    $admin = gdprAdmin();
    $other = gdprAdmin();
    [$sam] = gdprPerson();

    asGdprAdmin($this, $admin)->delete(route('admin.users.erase', $admin), ['confirm_email' => $admin->email])->assertSessionHasErrors('person');
    asGdprAdmin($this, $admin)->delete(route('admin.users.erase', $other), ['confirm_email' => $other->email])->assertSessionHasErrors('person');

    asGdprAdmin($this, $admin)->delete(route('admin.users.erase', $sam), ['confirm_email' => 'sam@example.com']);
    $erased = $sam->fresh();
    asGdprAdmin($this, $admin)->delete(route('admin.users.erase', $erased), ['confirm_email' => $erased->email])->assertSessionHasErrors('person');
    asGdprAdmin($this, $admin)->post(route('admin.users.data-export', $erased))->assertSessionHasErrors('person');

    expect($admin->fresh()->isErased())->toBeFalse()
        ->and($other->fresh()->isErased())->toBeFalse()
        ->and(AuditEvent::where('action', 'platform.user_erased')->count())->toBe(1);
});

test('erased people are marked on the People list and their page shows no actions', function () {
    [$sam] = gdprPerson();
    asGdprAdmin($this)->delete(route('admin.users.erase', $sam), ['confirm_email' => 'sam@example.com']);

    asGdprAdmin($this)->get(route('admin.users'))->assertSee('Erased')->assertDontSee('sam@example.com');
    asGdprAdmin($this)->get(route('admin.users.show', $sam))
        ->assertOk()
        ->assertSee('Erased on')
        ->assertDontSee('Send export')
        ->assertDontSee('Send reset link');
});

test('erased_at cannot be set through mass assignment', function () {
    [$sam] = gdprPerson();
    $sam->update(['name' => 'Sam', 'erased_at' => now()]);

    expect($sam->fresh()->isErased())->toBeFalse();
});
