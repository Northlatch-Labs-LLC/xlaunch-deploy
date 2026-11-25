<?php

use App\Livewire\Server\New\ByIp;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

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

    $this->teamA = Team::factory()->create();
    $this->userA = User::factory()->create();
    $this->teamA->members()->attach($this->userA->id, ['role' => 'owner']);

    $this->teamB = Team::factory()->create();
    $this->userB = User::factory()->create();
    $this->teamB->members()->attach($this->userB->id, ['role' => 'owner']);

    // Team B's credential: the resource team A must never be able to bind.
    $this->foreignKey = PrivateKey::query()->create([
        'team_id' => $this->teamB->id,
        'name' => 'team-b-key',
        'private_key' => "-----BEGIN OPENSSH PRIVATE KEY-----\ntest\n-----END OPENSSH PRIVATE KEY-----\n",
        'is_git_related' => false,
    ]);

    $this->actingAs($this->userA);
    session(['currentTeam' => $this->teamA]);
});

it('rejects binding another team private key via validation', function () {
    Livewire::test(ByIp::class, [
        'private_keys' => PrivateKey::ownedByCurrentTeam()->get(),
    ])
        ->set('name', 'attacker-server')
        ->set('ip', '10.0.0.99')
        ->set('private_key_id', $this->foreignKey->id)
        ->call('submit')
        ->assertHasErrors(['private_key_id']);

    // Nothing was created with the foreign key.
    expect(Server::where('private_key_id', $this->foreignKey->id)->exists())->toBeFalse();
});

it('accepts a key owned by the acting team', function () {
    $ownKey = PrivateKey::query()->create([
        'team_id' => $this->teamA->id,
        'name' => 'team-a-key',
        'private_key' => "-----BEGIN OPENSSH PRIVATE KEY-----\ntest\n-----END OPENSSH PRIVATE KEY-----\n",
        'is_git_related' => false,
    ]);

    Livewire::test(ByIp::class, [
        'private_keys' => PrivateKey::ownedByCurrentTeam()->get(),
    ])
        ->set('name', 'own-server')
        ->set('ip', '10.0.0.100')
        ->set('private_key_id', $ownKey->id)
        ->call('submit')
        ->assertHasNoErrors(['private_key_id']);

    expect(Server::where('private_key_id', $ownKey->id)->where('team_id', $this->teamA->id)->exists())->toBeTrue();
});
