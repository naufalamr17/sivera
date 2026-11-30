<?php

use App\Http\Middleware\EnsureHttps;
use App\Models\Application;
use App\Models\ApplicationCredential;
use App\Models\Issue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('keeps viewers read only and lets admins handle issues', function () {
    $viewer = User::factory()->create(['role' => 'viewer']);
    $admin = User::factory()->admin()->create();
    $issue = Issue::factory()->create();

    $this->actingAs($viewer)->get('/dashboard')->assertOk();
    $this->actingAs($viewer)->get(route('issues.show', $issue))->assertOk()->assertDontSee('Update issue');
    $update = ['status' => 'RESOLVED', 'severity' => 'WARNING', 'comment' => 'Confirmed recovery.'];
    $this->actingAs($viewer)->patch(route('issues.update', $issue), $update)->assertForbidden();
    $this->actingAs($viewer)->post(route('applications.store'), ['name' => 'Test'])->assertForbidden();
    $this->actingAs($viewer)->get(route('users.index'))->assertForbidden();
    $this->actingAs($viewer)->get(route('audit.index'))->assertForbidden();
    $this->actingAs($viewer)->get(route('api-logs.index'))->assertForbidden();

    $this->actingAs($admin)->get(route('issues.show', $issue))
        ->assertSee('NEW (current)')->assertSee('Update issue')
        ->assertDontSee('Update status')->assertDontSee('Update severity')->assertDontSee('Add comment');
    $this->patch(route('issues.update', $issue), $update)->assertRedirect(route('issues.show', $issue));
    $issue->refresh();
    expect($issue->status)->toBe('RESOLVED')->and($issue->severity)->toBe('WARNING')
        ->and($issue->resolved_at)->not->toBeNull();
    $this->assertDatabaseHas('issue_status_histories', ['issue_id' => $issue->id, 'from_status' => 'NEW', 'to_status' => 'RESOLVED', 'changed_by' => $admin->id]);
    $this->assertDatabaseHas('issue_alerts', ['issue_id' => $issue->id, 'type' => 'status_changed', 'status' => 'RESOLVED']);
    $this->assertDatabaseHas('issue_comments', ['issue_id' => $issue->id, 'user_id' => $admin->id, 'comment' => 'Confirmed recovery.']);
    foreach (['issue.status_changed', 'issue.severity_changed', 'issue.comment_added'] as $action) {
        $this->assertDatabaseHas('audit_logs', ['action' => $action, 'subject_id' => $issue->id, 'user_id' => $admin->id]);
    }
});

it('rejects invalid issue updates before saving any changes', function (array $fields, string $error) {
    $issue = Issue::factory()->create(['severity' => 'ERROR', 'status' => 'NEW']);
    $update = $fields + ['status' => 'RESOLVED', 'severity' => 'WARNING'];

    $this->actingAs(User::factory()->admin()->create())->patch(route('issues.update', $issue), $update)
        ->assertSessionHasErrors($error);

    $this->assertDatabaseHas('issues', ['id' => $issue->id, 'status' => 'NEW', 'severity' => 'ERROR', 'resolved_at' => null]);
    $this->assertDatabaseEmpty('issue_comments');
    $this->assertDatabaseEmpty('issue_status_histories');
    $this->assertDatabaseEmpty('issue_alerts');
    $this->assertDatabaseMissing('audit_logs', ['subject_type' => Issue::class, 'subject_id' => $issue->id]);
})->with([
    'missing comment' => [[], 'comment'],
    'whitespace comment' => [['comment' => " \t\n "], 'comment'],
    'overlong comment' => [['comment' => str_repeat('a', 5001)], 'comment'],
    'invalid status' => [['status' => 'INVALID', 'comment' => 'Investigating.'], 'status'],
    'invalid severity' => [['severity' => 'INVALID', 'comment' => 'Investigating.'], 'severity'],
]);

it('requires a comment on the original issue update routes too', function (string $route, array $fields) {
    $issue = Issue::factory()->create();
    $this->actingAs(User::factory()->admin()->create())->post(route($route, $issue), $fields)
        ->assertSessionHasErrors('comment');

    $this->assertDatabaseHas('issues', ['id' => $issue->id, 'status' => 'NEW', 'severity' => 'ERROR']);
    $this->assertDatabaseEmpty('issue_comments');
})->with([
    'status' => ['issues.status', ['status' => 'ACKNOWLEDGED']],
    'severity' => ['issues.severity', ['severity' => 'CRITICAL']],
]);

it('adds a comment with the current selections without changing the issue or alerting', function () {
    $issue = Issue::factory()->create(['severity' => 'ERROR', 'status' => 'NEW']);
    $this->actingAs(User::factory()->admin()->create())->patch(route('issues.update', $issue), [
        'status' => '', 'severity' => '', 'comment' => 'Waiting for more detail.',
    ])->assertRedirect(route('issues.show', $issue));

    $this->assertDatabaseHas('issues', ['id' => $issue->id, 'status' => 'NEW', 'severity' => 'ERROR']);
    $this->assertDatabaseHas('issue_comments', ['issue_id' => $issue->id, 'comment' => 'Waiting for more detail.']);
    $this->assertDatabaseEmpty('issue_status_histories');
    $this->assertDatabaseEmpty('issue_alerts');
});

it('stores generated credentials encrypted and exposes the secret only once', function () {
    $admin = User::factory()->admin()->create();
    $application = Application::factory()->create();

    $response = $this->actingAs($admin)->post(route('credentials.store', $application));
    $response->assertRedirect();
    $credential = $application->credentials()->firstOrFail();
    $secret = session('new_credential.secret');

    expect($secret)->toBeString()
        ->and($credential->encrypted_secret)->toBe($secret)
        ->and(DB::table('application_credentials')->value('encrypted_secret'))->not->toBe($secret);

    $this->get(route('applications.show', $application))->assertSee($secret);
    $this->get(route('applications.show', $application))->assertDontSee($secret);
});

it('lets admins manage users but prevents self deactivation', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)->post(route('users.store'), [
        'name' => 'Viewer SIVERA',
        'email' => 'viewer@example.test',
        'role' => 'viewer',
        'is_active' => '1',
        'password' => 'test1234',
        'password_confirmation' => 'test1234',
    ])->assertRedirect(route('users.index'));

    expect(User::query()->where('email', 'viewer@example.test')->firstOrFail()->role)->toBe('viewer');

    $this->put(route('users.update', $admin), [
        'name' => $admin->name,
        'email' => $admin->email,
        'role' => 'viewer',
        'is_active' => '0',
    ])->assertSessionHasErrors('role');

    expect($admin->fresh()->role)->toBe('admin')
        ->and($admin->fresh()->is_active)->toBeTrue();
});

it('rejects seven-character passwords when admins create or update users', function (string $action) {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    $hash = $user->password;
    $payload = [
        'name' => 'Viewer SIVERA',
        'email' => 'short-password@example.test',
        'role' => 'viewer',
        'is_active' => '1',
        'password' => 'short12',
        'password_confirmation' => 'short12',
    ];

    $this->actingAs($admin);
    $response = $action === 'create'
        ? $this->post(route('users.store'), $payload)
        : $this->put(route('users.update', $user), $payload);

    $response->assertSessionHasErrors('password');
    $this->assertDatabaseMissing('users', ['email' => $payload['email']]);
    expect($user->fresh()->password)->toBe($hash);
})->with(['create', 'update']);

it('rotates credentials with a grace period and revokes them', function () {
    $admin = User::factory()->admin()->create();
    $application = Application::factory()->create();
    $previous = ApplicationCredential::factory()->for($application)->create();

    $this->actingAs($admin)->post(route('credentials.rotate', $application))->assertRedirect();
    expect($previous->fresh()->expires_at)->not->toBeNull()
        ->and($application->credentials()->count())->toBe(2);

    $this->post(route('credentials.revoke', [$application, $previous]))->assertRedirect();
    expect($previous->fresh()->is_active)->toBeFalse();
});

it('authenticates existing active users and exposes a minimal health response', function () {
    $viewer = User::factory()->create();
    $this->get('/health')->assertExactJson(['status' => 'ok']);
    $this->get(route('login'))->assertOk()->assertSee('Loading SIVERA');
    $this->post(route('login.store'), ['email' => $viewer->email, 'password' => 'password'])
        ->assertRedirect(route('dashboard'));
    $this->get(route('dashboard'))->assertOk()->assertSee('Loading SIVERA');
    $this->get(route('applications.index'))->assertOk()->assertSee('Loading SIVERA');
});

it('rejects insecure production requests', function () {
    $environment = app()->environment();
    app()->detectEnvironment(fn () => 'production');
    $middleware = new EnsureHttps;

    expect($middleware->handle(Request::create('http://example.test/dashboard'), fn () => response('ok'))->getStatusCode())->toBe(403)
        ->and($middleware->handle(Request::create('http://example.test/api/v1/events', 'POST'), fn () => response('ok'))->getStatusCode())->toBe(401);

    app()->detectEnvironment(fn () => $environment);
});
