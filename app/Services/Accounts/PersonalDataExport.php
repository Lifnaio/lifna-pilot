<?php

namespace App\Services\Accounts;

use App\Models\AuditEvent;
use App\Models\ChatFile;
use App\Models\ChatImage;
use App\Models\FeatureRequest;
use App\Models\FeatureVote;
use App\Models\FigmaConnection;
use App\Models\GitLabConnection;
use App\Models\JiraAccountMatch;
use App\Models\JiraConnection;
use App\Models\PushDevice;
use App\Models\SupportRequest;
use App\Models\Task;
use App\Models\TaskDesign;
use App\Models\TaskMessage;
use App\Models\TaskNote;
use App\Models\TermsAcceptance;
use App\Models\User;

/**
 * Everything Pilot holds about one person, for a GDPR access request. Tokens and password hashes are
 * left out: they are credentials, not information about the person, and must never leave Pilot.
 */
class PersonalDataExport
{
    /** @return array<string, mixed> */
    public function build(User $user): array
    {
        $date = fn ($value) => $value?->toIso8601String();

        return [
            'exported_at' => now()->toIso8601String(),
            'account' => [
                'name' => $user->name,
                'email' => $user->email,
                'email_when_needed' => (bool) $user->email_when_needed,
                'email_review_requests' => (bool) $user->email_review_requests,
                'email_testing_requests' => (bool) $user->email_testing_requests,
                'email_failures' => (bool) $user->email_failures,
                ...collect([...User::PUSH_PREFERENCES, 'push_task_names', 'app_badge'])->mapWithKeys(fn (string $field) => [$field => (bool) $user->{$field}])->all(),
                'dashboard_layout' => $user->dashboard_layout,
                'github_username' => $user->github_username,
                'github_linked_at' => $date($user->github_linked_at),
                'created_at' => $date($user->created_at),
                'last_seen_at' => $date($user->last_seen_at),
            ],
            'terms_accepted' => TermsAcceptance::where('user_id', $user->id)->orderBy('id')->get()->map(fn ($t) => [
                'version' => $t->version,
                'accepted_at' => $date($t->accepted_at),
            ])->all(),
            'teams' => $user->organisations()->orderBy('name')->get()->map(fn ($team) => [
                'name' => $team->name,
                'personal' => (bool) $team->personal,
                'role' => $team->membership->role->value,
                'joined_at' => $date($team->membership->created_at),
            ])->all(),
            'connections' => [
                'jira' => JiraConnection::with('organisation')->where('user_id', $user->id)->get()->map(fn ($c) => [
                    'team' => $c->organisation?->name,
                    'connected_at' => $date($c->created_at),
                ])->all(),
                'jira_accounts_confirmed_by_hand' => JiraAccountMatch::with('organisation')->where('user_id', $user->id)->get()->map(fn ($m) => [
                    'team' => $m->organisation?->name,
                    'account_id' => $m->account_id,
                    'account_name' => $m->account_name,
                    'confirmed_at' => $date($m->updated_at),
                ])->all(),
                'gitlab' => GitLabConnection::with('organisation')->where('user_id', $user->id)->get()->map(fn ($c) => [
                    'team' => $c->organisation?->name,
                    'host' => $c->host,
                    'username' => $c->gitlab_username,
                    'connected_at' => $date($c->created_at),
                ])->all(),
                'figma' => FigmaConnection::where('user_id', $user->id)->get()->map(fn ($c) => [
                    'account_id' => $c->figma_user_id,
                    'name' => $c->name,
                    'connected_at' => $date($c->created_at),
                ])->all(),
            ],
            'push_devices' => PushDevice::where('user_id', $user->id)->orderBy('id')->get()->map(fn ($d) => [
                'name' => $d->name,
                'added_at' => $date($d->created_at),
                'last_used_at' => $date($d->last_used_at),
            ])->all(),
            'tasks_started' => Task::withTrashed()->with('project')->where('created_by', $user->id)->orderBy('id')->get()->map(fn ($t) => [
                'project' => $t->project?->name,
                'title' => $t->title,
                'description' => $t->description,
                'status' => $t->status,
                'created_at' => $date($t->created_at),
            ])->all(),
            'chat_messages' => TaskMessage::with('task')->where('user_id', $user->id)->where('role', TaskMessage::ROLE_USER)->orderBy('id')->get()->map(fn ($m) => [
                'task' => $m->task?->title,
                'body' => $m->body,
                'sent_at' => $date($m->created_at),
            ])->all(),
            'chat_images' => ChatImage::with('task')->where('user_id', $user->id)->orderBy('id')->get()->map(fn ($i) => [
                'task' => $i->task?->title,
                'filename' => $i->filename,
                'type' => $i->mime_type,
                'size' => $i->size,
                'sent_at' => $date($i->created_at),
            ])->all(),
            'figma_designs' => TaskDesign::with('task')->where('user_id', $user->id)->orderBy('id')->get()->map(fn ($d) => [
                'task' => $d->task?->title,
                'name' => $d->name,
                'file' => $d->file_name,
                'link' => $d->url(),
                'added_at' => $date($d->created_at),
            ])->all(),
            'chat_files' => ChatFile::with('task')->where('user_id', $user->id)->orderBy('id')->get()->map(fn ($f) => [
                'task' => $f->task?->title,
                'filename' => $f->filename,
                'size' => $f->size,
                'sent_at' => $date($f->created_at),
            ])->all(),
            'task_notes' => TaskNote::with('task')->where('user_id', $user->id)->orderBy('id')->get()->map(fn ($n) => [
                'task' => $n->task?->title,
                'body' => $n->body,
                'written_at' => $date($n->created_at),
            ])->all(),
            'support_requests' => SupportRequest::where('user_id', $user->id)->orderBy('id')->get()->map(fn ($r) => [
                'topic' => $r->topic,
                'subject' => $r->subject,
                'body' => $r->body,
                'sent_at' => $date($r->created_at),
            ])->all(),
            'feature_votes' => FeatureVote::where('user_id', $user->id)->orderBy('id')->get()->map(fn ($v) => [
                'repository' => $v->repository,
                'issue' => $v->issue_number,
                'voted_at' => $date($v->created_at),
            ])->all(),
            'feature_requests' => FeatureRequest::where('user_id', $user->id)->orderBy('id')->get()->map(fn ($r) => [
                'title' => $r->title,
                'body' => $r->body,
                'status' => $r->status,
                'reply' => $r->reply,
                'sent_at' => $date($r->created_at),
            ])->all(),
            // Only what they did and when: metadata can name other people, whose data isn't theirs to receive.
            'activity' => AuditEvent::with('organisation')->where('actor_id', $user->id)->orderBy('id')->get()->map(fn ($e) => [
                'action' => $e->action,
                'team' => $e->organisation?->name,
                'at' => $date($e->created_at),
            ])->all(),
        ];
    }
}
