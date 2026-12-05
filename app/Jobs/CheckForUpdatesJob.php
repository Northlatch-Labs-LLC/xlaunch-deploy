<?php

namespace App\Jobs;

use App\Actions\Server\UpdateXlaunch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CheckForUpdatesJob implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        try {
            if (isDev() || isCloud()) {
                return;
            }
            $settings = instanceSettings();
            $response = Http::retry(3, 1000)->get(config('constants.xlaunch.versions_url'));
            if ($response->successful()) {
                // The fetched file seeds local version state and feeds the update
                // chain, so verify it against its published checksum when the CDN
                // provides one. A mismatch is fatal (the CDN is left untouched
                // below); an unpublished checksum (404) is tolerated until the
                // release pipeline starts publishing one.
                $this->assertVersionsChecksumMatches($response->body());

                $versions = $response->json();

                $latest_version = data_get($versions, 'xlaunch.v4.version');
                $current_version = config('constants.xlaunch.version');

                // Read existing cached version
                $existingVersions = null;
                $existingXlaunchVersion = null;
                if (File::exists(base_path('versions.json'))) {
                    $existingVersions = json_decode(File::get(base_path('versions.json')), true);
                    $existingXlaunchVersion = data_get($existingVersions, 'xlaunch.v4.version');
                }

                // Determine the BEST version to use (CDN, cache, or current)
                $bestVersion = $latest_version;

                // Check if cache has newer version than CDN
                if ($existingXlaunchVersion && version_compare($existingXlaunchVersion, $bestVersion, '>')) {
                    Log::warning('CDN served older Xlaunch version than cache', [
                        'cdn_version' => $latest_version,
                        'cached_version' => $existingXlaunchVersion,
                        'current_version' => $current_version,
                    ]);
                    $bestVersion = $existingXlaunchVersion;
                }

                // CRITICAL: Never allow bestVersion to be older than currently running version
                if (version_compare($bestVersion, $current_version, '<')) {
                    Log::warning('Version downgrade prevented in CheckForUpdatesJob', [
                        'cdn_version' => $latest_version,
                        'cached_version' => $existingXlaunchVersion,
                        'current_version' => $current_version,
                        'attempted_best' => $bestVersion,
                        'using' => $current_version,
                    ]);
                    $bestVersion = $current_version;
                }

                // Use data_set() for safe mutation (fixes #3)
                data_set($versions, 'xlaunch.v4.version', $bestVersion);
                $latest_version = $bestVersion;

                // ALWAYS write versions.json (for Sentinel, Helper, Traefik updates)
                File::put(base_path('versions.json'), json_encode($versions, JSON_PRETTY_PRINT));

                // Invalidate cache to ensure fresh data is loaded
                invalidate_versions_cache();

                CheckTraefikVersionJob::dispatch();

                // Only mark new version available if Xlaunch version actually increased
                if (version_compare($latest_version, $current_version, '>')) {
                    // New version available
                    $settings->update(['new_version_available' => true]);
                } else {
                    $settings->update(['new_version_available' => false]);
                }
            }
        } catch (\Throwable $e) {
            // Consider implementing a notification to administrators
        }
    }

    /**
     * Verify the fetched versions.json against its published checksum file
     * ("<hex digest>  <filename>"). A mismatch aborts the refresh (fail closed);
     * a checksum that is not published at all (404) is tolerated for now so
     * instances keep working until the release pipeline starts publishing one.
     */
    private function assertVersionsChecksumMatches(string $content): void
    {
        $checksumUrl = config('constants.xlaunch.versions_url').'.sha256';
        $checksumResponse = Http::retry(3, 1000, throw: false)->get($checksumUrl);

        if (! $checksumResponse->successful()) {
            Log::info('No published checksum for versions.json; skipping verification.', [
                'checksum_url' => $checksumUrl,
                'status' => $checksumResponse->status(),
            ]);

            return;
        }

        UpdateXlaunch::assertSha256Matches($content, $checksumResponse->body(), 'versions.json');
    }
}
