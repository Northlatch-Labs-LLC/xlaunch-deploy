<?php

namespace App\Providers;

use App\Models\PersonalAccessToken;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\Sanctum;
use Stripe\StripeClient;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // stripe-php >= 17 reads max_network_retries only at client construction; later
        // Stripe::setMaxNetworkRetries() calls are ignored. Set it here so every client
        // resolved from the container (checkout, webhooks, jobs) retries transient
        // network failures twice — the behaviour CreateCheckoutSession used to attempt
        // via the global setter. v23's constructor takes a single config array
        // (['api_key' => …]); the old ($apiKey, $config) two-argument form is gone.
        $this->app->bind(StripeClient::class, fn () => new StripeClient([
            'api_key' => config('subscription.stripe_api_key'),
            'max_network_retries' => 2,
        ]));
    }

    public function boot(): void
    {
        $this->configureCommands();

        $this->configureModels();
        $this->configurePasswords();
        $this->configureSanctumModel();
        $this->configureGitHubHttp();

    }

    private function configureCommands(): void
    {
        if (App::isProduction()) {
            DB::prohibitDestructiveCommands();
        }
    }

    private function configureModels(): void
    {
        // Disabled because it's causing issues with the application
        // Model::shouldBeStrict();
    }

    private function configurePasswords(): void
    {
        Password::defaults(function () {
            return App::isProduction()
                ? Password::min(8)
                    ->mixedCase()
                    ->letters()
                    ->numbers()
                    ->symbols()
                    ->uncompromised()
                : Password::min(8)->letters();
        });
    }

    private function configureSanctumModel(): void
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);
    }

    private function configureGitHubHttp(): void
    {
        Http::macro('GitHub', function (string $api_url, ?string $github_access_token = null) {
            if ($github_access_token) {
                return Http::withHeaders([
                    'X-GitHub-Api-Version' => '2022-11-28',
                    'Accept' => 'application/vnd.github.v3+json',
                    'Authorization' => "Bearer $github_access_token",
                ])->baseUrl($api_url);
            } else {
                return Http::withHeaders([
                    'Accept' => 'application/vnd.github.v3+json',
                ])->baseUrl($api_url);
            }
        });

        Http::macro('GitLab', function (string $api_url, ?string $access_token = null) {
            $client = Http::withHeaders([
                'Accept' => 'application/json',
            ])->baseUrl($api_url);
            if ($access_token) {
                $client = $client->withToken($access_token);
            }

            return $client;
        });
    }
}
