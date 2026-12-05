<?php

use App\Models\GithubApp;
use App\Models\GitlabApp;
use App\Models\InstanceSettings;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'cache.default' => 'array',
        'session.driver' => 'array',
    ]);

    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create([
        'id' => 0,
        'is_api_enabled' => true,
    ]));

    $this->team = Team::factory()->create();
    $this->member = User::factory()->create();
    $this->team->members()->attach($this->member->id, ['role' => 'owner']);

    // Root team (id 0) admin = the operator authority for system-wide resources.
    $this->rootAdmin = User::factory()->create();
    Team::unguarded(fn () => Team::query()->create([
        'id' => 0,
        'name' => 'root',
    ]));
    $rootTeam = Team::find(0);
    $rootTeam->members()->attach($this->rootAdmin->id, ['role' => 'owner']);
});

it('rejects is_system_wide when a regular team admin saves a github app', function () {
    $this->actingAs($this->member);
    session(['currentTeam' => $this->team]);

    // The write is rejected outright — no silently downgraded row may exist.
    $create = fn () => GithubApp::create([
        'name' => 'member-app',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'team_id' => $this->team->id,
        'is_system_wide' => true, // Attacker-set via Livewire public property.
    ]);

    expect($create)->toThrow(ValidationException::class, 'Only instance administrators can make a source system-wide.');
    expect(GithubApp::where('name', 'member-app')->exists())->toBeFalse();
});

it('rejects is_system_wide when a regular team admin saves a gitlab app', function () {
    $this->actingAs($this->member);
    session(['currentTeam' => $this->team]);

    $create = fn () => GitlabApp::create([
        'name' => 'member-gitlab',
        'api_url' => 'https://gitlab.example.com/api/v4',
        'html_url' => 'https://gitlab.example.com',
        'team_id' => $this->team->id,
        'is_system_wide' => true,
    ]);

    expect($create)->toThrow(ValidationException::class, 'Only instance administrators can make a source system-wide.');
    expect(GitlabApp::where('name', 'member-gitlab')->exists())->toBeFalse();
});

it('keeps is_system_wide when a root team admin saves a github app', function () {
    $this->actingAs($this->rootAdmin);
    session(['currentTeam' => $this->team]);

    $app = GithubApp::create([
        'name' => 'operator-app',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'team_id' => $this->team->id,
        'is_system_wide' => true,
    ]);

    expect($app->refresh()->is_system_wide)->toBeTrue();
});

it('rejects a system-wide upgrade attempt on update by a regular member', function () {
    $app = GithubApp::create([
        'name' => 'existing-app',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'team_id' => $this->team->id,
        'is_system_wide' => false,
    ]);

    $this->actingAs($this->member);
    session(['currentTeam' => $this->team]);

    // The false→true transition is rejected, so the persisted state stays false.
    $upgrade = fn () => $app->update(['is_system_wide' => true]);

    expect($upgrade)->toThrow(ValidationException::class);
    expect($app->refresh()->is_system_wide)->toBeFalse();
});

it('rejects a system-wide grant made with no authenticated user', function () {
    $app = GithubApp::create([
        'name' => 'operator-published-2',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'team_id' => $this->team->id,
        'is_system_wide' => false,
    ]);

    // Simulate the queue worker: no authenticated user at all. System context is
    // not trusted to publish sources — that is an instance-admin act.
    auth()->logout();
    session()->forget('currentTeam');

    $upgrade = fn () => $app->update(['is_system_wide' => true]);

    expect($upgrade)->toThrow(ValidationException::class);
    expect($app->refresh()->is_system_wide)->toBeFalse();
});

it('lets the permission job save permission fields with no authenticated user', function () {
    $app = GithubApp::create([
        'name' => 'operator-published-3',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'team_id' => $this->team->id,
        'is_system_wide' => false,
    ]);

    // GithubAppPermissionJob persists permissions without touching is_system_wide;
    // that routine save must keep working for an unauthenticated queue worker.
    auth()->logout();
    session()->forget('currentTeam');

    $app->contents = 'read';
    $app->metadata = 'read';
    $app->pull_requests = 'read';
    $app->administration = 'read';
    $app->save();

    expect($app->refresh()->administration)->toBe('read');
});

it('keeps an already-system-wide app when a regular member merely saves it', function () {
    // Transition false→true is gated; keeping true→true by a non-admin writer must
    // not silently unpublish the operator's app either (it was already public).
    // The operator grant itself is made by the root admin.
    $this->actingAs($this->rootAdmin);

    $app = GithubApp::create([
        'name' => 'already-wide',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'team_id' => $this->team->id,
        'is_system_wide' => true,
    ]);

    $this->actingAs($this->member);
    session(['currentTeam' => $this->team]);

    $app->name = 'already-wide-renamed';
    $app->save();

    expect($app->refresh()->is_system_wide)->toBeTrue();
});
