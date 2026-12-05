<?php

use App\Livewire\Project\AddEmpty;
use App\Livewire\Security\PrivateKey\Create as PrivateKeyCreate;
use App\Livewire\Source\Github\Create as GithubSourceCreate;
use App\Livewire\Source\Gitlab\Create as GitlabSourceCreate;
use App\Livewire\Storage\Create as StorageCreate;
use App\Livewire\Team\Create as TeamCreate;
use App\Models\GithubApp;
use App\Models\GitlabApp;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\S3Storage;
use App\Models\Subscription;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// The subscription middleware exempts livewire/update, so write components
// mounted in modals are only guarded by the EnsuresActiveSubscription trait.
// The gate is scoped to Livewire update requests — the traffic the middleware
// exemption lets through. Initial server-side mounts must stay renderable:
// the shared layout embeds these components on every page, including the
// profile pages unsubscribed accounts are allowed to open. These tests pin
// that defense in place for every write component.

beforeEach(function () {
    config()->set('constants.xlaunch.self_hosted', false); // cloud mode
    config()->set('subscription.provider', 'stripe');

    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));

    $this->team = Team::factory()->create();
    $this->user = User::factory()->create(['email_verified_at' => now()]);
    $this->team->members()->attach($this->user->id, ['role' => 'owner']);

    $this->actingAs($this->user);
    session(['currentTeam' => $this->team]);
});

function activatePaidSubscriptionFor(Team $team): void
{
    Subscription::create([
        'team_id' => $team->id,
        'stripe_customer_id' => 'cus_test',
        'stripe_invoice_paid' => true,
        'payment_provider' => 'stripe',
    ]);
}

function activateGracePeriodSubscriptionFor(Team $team): void
{
    Subscription::create([
        'team_id' => $team->id,
        'stripe_customer_id' => 'cus_test',
        'stripe_invoice_paid' => false,
        'stripe_cancel_at_period_end' => true,
        'payment_provider' => 'stripe',
    ]);
}

/**
 * The gate answers the update request with a hard 302 to the subscription page
 * (mirroring DecideWhatToDoWithUser). Real update traffic flows through the
 * livewire.update route, so the gate only fires when the current request is
 * bound to that route.
 */
function withLivewireUpdateRouteRequest(): void
{
    $request = Request::create('/livewire/update', 'POST');
    $request->setRouteResolver(
        fn () => app('router')->getRoutes()->getByName('default.livewire.update')
    );
    app()->instance('request', $request);
}

function withRegularPageRequest(): void
{
    $request = Request::create(route('profile'), 'GET');
    $request->setRouteResolver(
        fn () => app('router')->getRoutes()->getByName('profile')
    );
    app()->instance('request', $request);
}

test('every write component enforces the subscription gate on livewire update requests', function () {
    $components = [
        TeamCreate::class,
        AddEmpty::class,
        StorageCreate::class,
        PrivateKeyCreate::class,
        GithubSourceCreate::class,
        GitlabSourceCreate::class,
    ];

    withLivewireUpdateRouteRequest();

    foreach ($components as $component) {
        // Direct contract: the boot hook answers the update request with the
        // subscription redirect before any write action runs.
        $thrown = null;

        try {
            (new $component)->bootEnsuresActiveSubscription();
        } catch (HttpResponseException $e) {
            $thrown = $e;
        }

        expect($thrown)->toBeInstanceOf(HttpResponseException::class)
            ->and($thrown->getResponse()->getTargetUrl())->toBe(route('subscription.index'));
    }

    // Outside the update endpoint the gate stays silent: a regular page GET
    // mounts these components through the shared layout, including on the
    // unsubscribed-reachable profile pages, and must still render.
    withRegularPageRequest();

    foreach ($components as $component) {
        expect((new $component)->bootEnsuresActiveSubscription())->toBeNull();
    }
});

test('an unsubscribed user is redirected away from write component updates', function () {
    $blocked = [
        [TeamCreate::class, 'submit', fn () => expect(Team::where('name', 'Blocked Team')->exists())->toBeFalse()],
        [AddEmpty::class, 'submit', fn () => expect(Project::count())->toBe(0)],
        [StorageCreate::class, 'submit', fn () => expect(S3Storage::count())->toBe(0)],
        [PrivateKeyCreate::class, 'createPrivateKey', fn () => expect(PrivateKey::count())->toBe(0)],
        [GithubSourceCreate::class, 'createGitHubApp', fn () => expect(GithubApp::count())->toBe(0)],
        [GitlabSourceCreate::class, 'createGitLabApp', fn () => expect(GitlabApp::count())->toBe(0)],
    ];

    foreach ($blocked as [$component, $action, $assertNothingWasWritten]) {
        // Mount the component the way a page render would (the gate must not
        // abort this)...
        $testable = Livewire::test($component);
        $snapshot = \Livewire\invade($testable)->lastState->getSnapshot();

        // ...then drive its write action through the real update endpoint,
        // exactly as an unsubscribed browser driving the mounted modal would.
        $response = $this->postJson('/livewire/update', [
            'components' => [
                [
                    'snapshot' => json_encode($snapshot),
                    'updates' => [],
                    'calls' => [
                        ['path' => '', 'method' => $action, 'params' => []],
                    ],
                ],
            ],
        ]);

        $response->assertStatus(302);
        $response->assertRedirect(route('subscription.index'));

        // The blocked action must not have performed its write.
        $assertNothingWasWritten();
    }
});

test('a subscribed user can create a team', function () {
    activatePaidSubscriptionFor($this->team);

    Livewire::test(TeamCreate::class)
        ->set('name', 'Paid Team')
        ->call('submit')
        ->assertRedirect();

    expect(Team::where('name', 'Paid Team')->exists())->toBeTrue();
});

test('a subscribed user can add an empty project', function () {
    activatePaidSubscriptionFor($this->team);

    Livewire::test(AddEmpty::class)
        ->set('name', 'Paid Project')
        ->call('submit')
        ->assertRedirect();

    expect(Project::where('name', 'Paid Project')->exists())->toBeTrue();
});

test('a subscribed user can create s3 storage', function () {
    activatePaidSubscriptionFor($this->team);

    // The gate must not block; the action itself runs and fails on the
    // (unfakeable) S3 connection check, so no row is created.
    Livewire::test(StorageCreate::class)
        ->set('name', 'Paid Storage')
        ->set('description', 'storage')
        ->set('key', 'key')
        ->set('secret', 'secret')
        ->set('bucket', 'paid-bucket')
        ->call('submit')
        ->assertDispatched('error');

    expect(S3Storage::where('name', 'Paid Storage')->exists())->toBeFalse();
});

test('a subscribed user can create a private key', function () {
    activatePaidSubscriptionFor($this->team);
    Storage::fake('ssh-keys');

    Livewire::test(PrivateKeyCreate::class)
        ->set('name', 'Paid Key')
        ->set('value', validSubscriptionTestPrivateKey())
        ->call('createPrivateKey')
        ->assertRedirect();

    expect(PrivateKey::where('name', 'Paid Key')->exists())->toBeTrue();
});

test('a subscribed user can create a github source', function () {
    activatePaidSubscriptionFor($this->team);

    Livewire::test(GithubSourceCreate::class)
        ->set('name', 'Paid Source')
        ->call('createGitHubApp')
        ->assertRedirect();

    expect(GithubApp::where('name', 'Paid Source')->exists())->toBeTrue();
});

test('a subscribed user can create a gitlab source', function () {
    activatePaidSubscriptionFor($this->team);

    Livewire::test(GitlabSourceCreate::class)
        ->set('name', 'Paid GitLab Source')
        ->call('createGitLabApp')
        ->assertRedirect();

    expect(GitlabApp::where('name', 'Paid GitLab Source')->exists())->toBeTrue();
});

test('a user on a grace period subscription can use a write component', function () {
    activateGracePeriodSubscriptionFor($this->team);

    Livewire::test(TeamCreate::class)
        ->set('name', 'Grace Team')
        ->call('submit')
        ->assertRedirect();

    expect(Team::where('name', 'Grace Team')->exists())->toBeTrue();
});

test('the gate stays silent on self-hosted instances', function () {
    config()->set('constants.xlaunch.self_hosted', true);

    Livewire::test(TeamCreate::class)
        ->set('name', 'Self Hosted Team')
        ->call('submit')
        ->assertRedirect();

    expect(Team::where('name', 'Self Hosted Team')->exists())->toBeTrue();
});

/**
 * Generate an in-process RSA PEM so no external key fixture is needed; the key
 * is only used as input to the component and is never a real credential.
 */
function validSubscriptionTestPrivateKey(): string
{
    $key = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);

    openssl_pkey_export($key, $pem);

    return $pem;
}
