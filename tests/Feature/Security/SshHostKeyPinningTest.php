<?php

use App\Helpers\SshMultiplexingHelper;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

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
    $this->user = User::factory()->create();
    $this->team->members()->attach($this->user->id, ['role' => 'owner']);
    $this->actingAs($this->user);
    session(['currentTeam' => $this->team]);

    $key = PrivateKey::query()->create([
        'team_id' => $this->team->id,
        'name' => 'test-key',
        'private_key' => "-----BEGIN OPENSSH PRIVATE KEY-----\ntest\n-----END OPENSSH PRIVATE KEY-----\n",
        'is_git_related' => false,
    ]);

    $this->server = Server::factory()->create([
        'team_id' => $this->team->id,
        'ip' => '10.0.0.42',
        'private_key_id' => $key->id,
    ]);
});

it('uses accept-new (TOFU) when no pin exists and yes once pinned', function () {
    // Unpinned: first connection records the host key, refuses nothing.
    $options = SshMultiplexingHelper::hostKeyVerificationOptions($this->server);
    expect($options)->toContain('StrictHostKeyChecking=accept-new');
    expect($options)->not->toContain('/dev/null');

    // Simulate the pin landing on disk (ssh accept-new writes it on success).
    Storage::disk('ssh-keys')->put('known_hosts@'.$this->server->uuid, '10.0.0.42 ssh-ed25519 AAAA');

    $options = SshMultiplexingHelper::hostKeyVerificationOptions($this->server);
    expect($options)->toContain('StrictHostKeyChecking=yes');
    expect($options)->not->toContain('/dev/null');
});

it('never disables host key checking', function () {
    Storage::disk('ssh-keys')->delete('known_hosts@'.$this->server->uuid);

    $unpinned = SshMultiplexingHelper::hostKeyVerificationOptions($this->server);
    expect($unpinned)->toContain('accept-new');

    Storage::disk('ssh-keys')->put('known_hosts@'.$this->server->uuid, '10.0.0.42 ssh-ed25519 AAAA');

    $pinned = SshMultiplexingHelper::hostKeyVerificationOptions($this->server);
    expect($pinned)->toContain('StrictHostKeyChecking=yes');

    // The old insecure mode is gone from both paths.
    expect($unpinned.$pinned)->not->toContain('StrictHostKeyChecking=no');
});

it('records and resets the host key fingerprint', function () {
    Storage::disk('ssh-keys')->put('known_hosts@'.$this->server->uuid, '10.0.0.42 ssh-ed25519 AAAA');

    Process::fake([
        'ssh-keygen -lf *' => Process::result('256 SHA256:AbCdEf1234567890 sha256! (ED25519)', '', 0),
    ]);

    $fingerprint = SshMultiplexingHelper::recordHostKeyFingerprint($this->server);

    expect($fingerprint)->toBe('SHA256:AbCdEf1234567890');
    expect($this->server->settings->refresh()->host_key_fingerprint)->toBe('SHA256:AbCdEf1234567890');

    SshMultiplexingHelper::resetHostKeyPin($this->server);

    expect($this->server->settings->refresh()->host_key_fingerprint)->toBeNull();
    expect(Storage::disk('ssh-keys')->exists('known_hosts@'.$this->server->uuid))->toBeFalse();
});

it('audits a host key mismatch on a pinned server', function () {
    Storage::disk('ssh-keys')->put('known_hosts@'.$this->server->uuid, '10.0.0.42 ssh-ed25519 AAAA');
    $this->server->settings->update(['host_key_fingerprint' => 'SHA256:pinned']);

    Log::spy();

    SshMultiplexingHelper::auditHostKeyMismatchIfPinned(
        $this->server,
        '@   Warning: remote host identification has changed! It is also possible that a host key has just been changed.'
    );

    Log::assertLogged('error', fn ($message, $context) => $context['server_uuid'] === $this->server->uuid);
});

it('does not audit an ordinary connection failure on an unpinned server', function () {
    Log::spy();

    SshMultiplexingHelper::auditHostKeyMismatchIfPinned(
        $this->server,
        'ssh: connect to host 10.0.0.42 port 22: Connection refused'
    );

    Log::assertNotLogged('error');
});
