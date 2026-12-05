<?php

namespace App\Jobs;

use App\Actions\Server\UpdateXlaunch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PullTemplatesFromCDN implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 60;

    public function __construct()
    {
        $this->onQueue('high');
    }

    public function handle(): void
    {
        try {
            if (isDev()) {
                return;
            }
            // Xlaunch ships its own bundle in templates/. Remote refresh is opt-in
            // so a self-hosted instance never depends on an external CDN.
            if (! config('constants.services.refresh_from_cdn')) {
                return;
            }
            $response = Http::retry(3, 1000, throw: false)
                ->timeout(60)
                ->connectTimeout(10)
                ->get(config('constants.services.official'));
            if ($response->successful()) {
                // The bundle is parsed and served to users, so verify it against
                // its published checksum when the CDN provides one. A mismatch is
                // fatal; an unpublished checksum (404) is tolerated until the
                // release pipeline starts publishing one.
                $this->assertTemplatesChecksumMatches($response->body());

                // Shared cache so Cloud HTTP nodes see the same bundle Horizon pulled.
                store_service_templates_bundle($response->body());
            } else {
                Log::error('PullTemplatesFromCDN failed', [
                    'status' => $response->status(),
                    'body' => str($response->body())->limit(500)->toString(),
                ]);
                send_internal_notification('PullTemplatesAndVersions failed with: '.$response->status().' '.$response->body());
            }
        } catch (\Throwable $e) {
            Log::error('PullTemplatesFromCDN exception', [
                'message' => $e->getMessage(),
            ]);
            send_internal_notification('PullTemplatesAndVersions failed with: '.$e->getMessage());
        }
    }

    /**
     * Verify the fetched service-templates bundle against its published checksum
     * file ("<hex digest>  <filename>"). A mismatch aborts the refresh (fail
     * closed); a checksum that is not published at all (404) is tolerated until
     * the release pipeline starts publishing one.
     */
    private function assertTemplatesChecksumMatches(string $content): void
    {
        $checksumUrl = config('constants.services.official').'.sha256';
        $checksumResponse = Http::retry(3, 1000, throw: false)
            ->timeout(30)
            ->connectTimeout(10)
            ->get($checksumUrl);

        if (! $checksumResponse->successful()) {
            Log::info('No published checksum for the service-templates bundle; skipping verification.', [
                'checksum_url' => $checksumUrl,
                'status' => $checksumResponse->status(),
            ]);

            return;
        }

        UpdateXlaunch::assertSha256Matches($content, $checksumResponse->body(), 'service-templates bundle');
    }
}
