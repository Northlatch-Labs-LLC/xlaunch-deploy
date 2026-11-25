<?php

use App\Models\GithubApp;
use App\Models\GitlabApp;
use App\Models\InstanceSettings;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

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

it('downgrades is_system_wide when a regular team admin saves a github app', function () {
    $this->actingAs($this->member);
    session(['currentTeam' => $this->team]);

    $app = GithubApp::create([
        'name' => 'member-app',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'team_id' => $this->team->id,
        'is_system_wide' => true, // Attacker-set via Livewire public property.
    ]);

    expect($app->refresh()->is_system_wide)->toBeFalse();
});

it('downgrades is_system_wide when a regular team admin saves a gitlab app', function () {
    $this->actingAs($this->member);
    session(['currentTeam' => $this->team]);

    $app = GitlabApp::create([
        'name' => 'member-gitlab',
        'api_url' => 'https://gitlab.example.com/api/v4',
        'html_url' => 'https://gitlab.example.com',
        'team_id' => $this->team->id,
        'is_system_wide' => true,
    ]);

    expect($app->refresh()->is_system_wide)->toBeFalse();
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

it('downgrades a system-wide upgrade attempt on update by a regular member', function () {
    $app = GithubApp::create([
        'name' => 'existing-app',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'team_id' => $this->team->id,
        'is_system_wide' => false,
    ]);

    $this->actingAs($this->member);
    session(['currentTeam' => $this->team]);

    $app->is_system_wide = true;
    $app->save();

    expect($app->refresh()->is_system_wide)->toBeFalse();
});

it('keeps the operator grant when the permission job saves with no session', function () {
    $app = GithubApp::create([
        'name' => 'operator-published-2',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'team_id' => $this->team->id,
        'is_system_wide' => false,
    ]);

    // Simulate the queue worker: no authenticated user at all.
    auth()->logout();
    session()->forget('currentTeam');

    $app->is_system_wide = true;
    $app->save();

    expect($app->refresh()->is_system_wide)->toBeTrue();
});

it('keeps an already-system-wide app when a regular member merely saves it', function () {
    // Transition false→true is gated; keeping true→true by a non-admin writer must
    // not silently unpublish the operator's app either (it was already public).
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
