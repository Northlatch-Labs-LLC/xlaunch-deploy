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
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// The subscription middleware exempts livewire/update, so write components
// mounted in modals are only guarded by the EnsuresActiveSubscription trait.
// These tests pin that defense in place for every write component.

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
 * (mirroring DecideWhatToDoWithUser). The Livewire test harness absorbs that
 * HttpResponseException into the component state, so the redirect is asserted
 * on the stored response rather than as a thrown exception.
 */
function assertSubscriptionGateRedirected($testable): void
{
    $response = \Livewire\invade($testable)->lastState->getResponse();

    expect($response)->not->toBeNull()
        ->and($response->getStatusCode())->toBe(302)
        ->and($response->getTargetUrl())->toBe(route('subscription.index'));
}

test('every write component enforces the subscription gate', function () {
    $components = [
        TeamCreate::class,
        AddEmpty::class,
        StorageCreate::class,
        PrivateKeyCreate::class,
        GithubSourceCreate::class,
        GitlabSourceCreate::class,
    ];

    foreach ($components as $component) {
        // Direct contract: the boot hook answers with the subscription redirect.
        $thrown = null;

        try {
            (new $component)->bootEnsuresActiveSubscription();
        } catch (HttpResponseException $e) {
            $thrown = $e;
        }

        expect($thrown)->toBeInstanceOf(HttpResponseException::class)
            ->and($thrown->getResponse()->getTargetUrl())->toBe(route('subscription.index'));
    }
});

test('an unsubscribed user is redirected away from every write component', function () {
    // The boot gate fires on mount, before any write action can run. The
    // Livewire test harness surfaces the HttpResponseException as the rendered
    // response, so each blocked component's initial state carries the redirect.
    $testable = Livewire::test(TeamCreate::class);
    assertSubscriptionGateRedirected($testable);
    expect(Team::where('name', 'Blocked Team')->exists())->toBeFalse();

    $testable = Livewire::test(AddEmpty::class);
    assertSubscriptionGateRedirected($testable);
    expect(Project::count())->toBe(0);

    $testable = Livewire::test(StorageCreate::class);
    assertSubscriptionGateRedirected($testable);
    expect(S3Storage::count())->toBe(0);

    Storage::fake('ssh-keys');
    $testable = Livewire::test(PrivateKeyCreate::class);
    assertSubscriptionGateRedirected($testable);
    expect(PrivateKey::count())->toBe(0);

    $testable = Livewire::test(GithubSourceCreate::class);
    assertSubscriptionGateRedirected($testable);
    expect(GithubApp::count())->toBe(0);

    $testable = Livewire::test(GitlabSourceCreate::class);
    assertSubscriptionGateRedirected($testable);
    expect(GitlabApp::count())->toBe(0);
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
