<?php

use App\Enums\OrganisationRole;
use App\Models\AiCredential;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\User;
use App\Services\AI\AnthropicKeyVerifier;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;

const GOOD_KEY = 'sk-ant-api03-good-key-1234';

beforeEach(function () {
    $this->app->instance(AnthropicKeyVerifier::class, new class extends AnthropicKeyVerifier
    {
        public array $checked = [];

        public function isValid(#[SensitiveParameter] string $apiKey): bool
        {
            $this->checked[] = $apiKey;

            return $apiKey === GOOD_KEY;
        }
    });
});

function aiMember(OrganisationRole $role = OrganisationRole::Admin): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);

    return [$user, $organisation];
}

test('an admin can save a verified Claude key, stored encrypted', function () {
    [$user, $organisation] = aiMember();

    $this->actingAs($user)->put(route('settings.ai.update'), ['api_key' => GOOD_KEY])
        ->assertRedirect(route('settings.ai'));

    $credential = AiCredential::sole();
    expect($credential->organisation_id)->toBe($organisation->id)
        ->and($credential->api_key)->toBe(GOOD_KEY)
        ->and($credential->key_hint)->toBe('1234')
        ->and($credential->verified_at)->not->toBeNull()
        ->and(DB::table('ai_credentials')->value('api_key'))->not->toContain('sk-ant');
});

test('the key is never shown back, only its last four characters', function () {
    [$user, $organisation] = aiMember();
    $this->actingAs($user)->put(route('settings.ai.update'), ['api_key' => GOOD_KEY]);

    $this->get(route('settings.ai'))
        ->assertOk()
        ->assertSee('1234')
        ->assertDontSee(GOOD_KEY)
        ->assertDontSee('good-key');

    expect(AiCredential::sole()->toArray())->not->toHaveKey('api_key');
});

test('a key Anthropic rejects is not saved and not flashed to the session', function () {
    [$user] = aiMember();

    $this->actingAs($user)->from(route('settings.ai'))
        ->put(route('settings.ai.update'), ['api_key' => 'sk-ant-api03-bad-key-9999'])
        ->assertSessionHasErrors('api_key')
        ->assertSessionMissing('_old_input.api_key');

    expect(AiCredential::count())->toBe(0);
});

test('something that is not an Anthropic key is rejected before any call', function () {
    [$user] = aiMember();

    $this->actingAs($user)->put(route('settings.ai.update'), ['api_key' => 'sk-proj-openai'])
        ->assertSessionHasErrors('api_key');

    expect(app(AnthropicKeyVerifier::class)->checked)->toBe([]);
});

test('saving is audited without the key', function () {
    [$user] = aiMember();
    $this->actingAs($user)->put(route('settings.ai.update'), ['api_key' => GOOD_KEY]);

    $event = AuditEvent::where('action', 'ai.credential.saved')->sole();
    expect($event->metadata)->toEqualCanonicalizing(['provider' => 'anthropic', 'key_hint' => '1234'])
        ->and(json_encode($event->toArray()))->not->toContain('good-key');
});

test('replacing a key keeps one credential per provider', function () {
    [$user] = aiMember();
    $this->actingAs($user)->put(route('settings.ai.update'), ['api_key' => GOOD_KEY]);
    $this->put(route('settings.ai.update'), ['api_key' => GOOD_KEY]);

    expect(AiCredential::count())->toBe(1);
});

test('an admin can remove the key', function () {
    [$user] = aiMember();
    $this->actingAs($user)->put(route('settings.ai.update'), ['api_key' => GOOD_KEY]);

    $this->delete(route('settings.ai.destroy'))->assertRedirect(route('settings.ai'));

    expect(AiCredential::count())->toBe(0)
        ->and(AuditEvent::where('action', 'ai.credential.removed')->exists())->toBeTrue();
});

test('developers, reviewers and viewers cannot see or change AI keys', function (OrganisationRole $role) {
    [$user] = aiMember($role);

    $this->actingAs($user)->get(route('settings.ai'))->assertForbidden();
    $this->put(route('settings.ai.update'), ['api_key' => GOOD_KEY])->assertForbidden();
    $this->delete(route('settings.ai.destroy'))->assertForbidden();
})->with([OrganisationRole::Developer, OrganisationRole::Reviewer, OrganisationRole::Viewer]);

test('another organisation\'s key is never shown or removed', function () {
    [$user] = aiMember();
    $other = Organisation::factory()->create();
    $other->aiCredentials()->create(['provider' => 'anthropic', 'api_key' => 'sk-ant-other', 'key_hint' => 'WXYZ']);

    $this->actingAs($user)->get(route('settings.ai'))->assertOk()->assertDontSee('WXYZ');
    $this->delete(route('settings.ai.destroy'))->assertNotFound();

    expect(AiCredential::count())->toBe(1);
});

test('the verifier accepts a key Anthropic lists models for and rejects a 401', function () {
    $models = json_encode(['data' => [['type' => 'model', 'id' => 'claude-opus-5-5', 'display_name' => 'Claude Opus 5.5', 'created_at' => '2026-01-01T00:00:00Z']], 'has_more' => false, 'first_id' => 'claude-opus-5-5', 'last_id' => 'claude-opus-5-5']);
    $error = json_encode(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']]);
    $history = [];
    $stack = HandlerStack::create(new MockHandler([
        new Response(200, ['Content-Type' => 'application/json'], $models),
        new Response(401, ['Content-Type' => 'application/json'], $error),
    ]));
    $stack->push(Middleware::history($history));
    $verifier = new AnthropicKeyVerifier(new Client(['handler' => $stack]));

    expect($verifier->isValid('sk-ant-good'))->toBeTrue()
        ->and($verifier->isValid('sk-ant-bad'))->toBeFalse()
        ->and((string) $history[0]['request']->getUri())->toBe('https://api.anthropic.com/v1/models')
        ->and($history[0]['request']->getHeaderLine('Authorization'))->toBe('Bearer sk-ant-good');
});
