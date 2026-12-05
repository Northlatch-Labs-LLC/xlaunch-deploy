<?php

namespace App\Actions\Server;

use App\Models\Server;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Lorisleiva\Actions\Concerns\AsAction;
use Symfony\Component\Process\Process;

class UpdateXlaunch
{
    use AsAction;

    public ?Server $server = null;

    public ?string $latestVersion = null;

    public ?string $currentVersion = null;

    public function handle($manual_update = false)
    {
        if (isDev()) {
            Sleep::for(10)->seconds();

            return;
        }
        $settings = instanceSettings();
        $this->server = Server::find(0);
        if (! $this->server) {
            return;
        }

        // Fetch fresh version from CDN instead of using cache
        try {
            $response = Http::retry(3, 1000)->timeout(10)
                ->get(config('constants.xlaunch.versions_url'));

            if ($response->successful()) {
                $versions = $response->json();
                $this->latestVersion = data_get($versions, 'xlaunch.v4.version');
            } else {
                // Fallback to cache if CDN unavailable
                $cacheVersion = get_latest_version_of_xlaunch();

                // Validate cache version against current running version
                if ($cacheVersion && version_compare($cacheVersion, config('constants.xlaunch.version'), '<')) {
                    Log::error('Failed to fetch fresh version from CDN and cache is corrupted/outdated', [
                        'cached_version' => $cacheVersion,
                        'current_version' => config('constants.xlaunch.version'),
                    ]);
                    throw new \Exception(
                        'Cannot determine latest version: CDN unavailable and cache version '.
                        "({$cacheVersion}) is older than running version (".config('constants.xlaunch.version').')'
                    );
                }

                $this->latestVersion = $cacheVersion;
                Log::warning('Failed to fetch fresh version from CDN (unsuccessful response), using validated cache', [
                    'version' => $cacheVersion,
                ]);
            }
        } catch (\Throwable $e) {
            $cacheVersion = get_latest_version_of_xlaunch();

            // Validate cache version against current running version
            if ($cacheVersion && version_compare($cacheVersion, config('constants.xlaunch.version'), '<')) {
                Log::error('Failed to fetch fresh version from CDN and cache is corrupted/outdated', [
                    'error' => $e->getMessage(),
                    'cached_version' => $cacheVersion,
                    'current_version' => config('constants.xlaunch.version'),
                ]);
                throw new \Exception(
                    'Cannot determine latest version: CDN unavailable and cache version '.
                    "({$cacheVersion}) is older than running version (".config('constants.xlaunch.version').')'
                );
            }

            $this->latestVersion = $cacheVersion;
            Log::warning('Failed to fetch fresh version from CDN, using validated cache', [
                'error' => $e->getMessage(),
                'version' => $cacheVersion,
            ]);
        }

        $this->currentVersion = config('constants.xlaunch.version');
        if (! $manual_update) {
            if (! $settings->is_auto_update_enabled) {
                return;
            }
            if ($this->latestVersion === $this->currentVersion) {
                return;
            }
            if (version_compare($this->latestVersion, $this->currentVersion, '<')) {
                return;
            }
        }

        // ALWAYS check for downgrades (even for manual updates)
        if (version_compare($this->latestVersion, $this->currentVersion, '<')) {
            Log::error('Downgrade prevented', [
                'target_version' => $this->latestVersion,
                'current_version' => $this->currentVersion,
                'manual_update' => $manual_update,
            ]);
            throw new \Exception(
                "Cannot downgrade from {$this->currentVersion} to {$this->latestVersion}. ".
                'If you need to downgrade, please do so manually via Docker commands.'
            );
        }

        $this->update();
        $settings->new_version_available = false;
        $settings->save();
    }

    private function update()
    {
        $latestHelperImageVersion = getHelperVersion();
        $registryUrl = xlaunchRegistryUrl();

        // The upgrade script runs as root on the target server, so it is fetched
        // and verified HERE (fail closed) and then pushed to the server over the
        // operator's own SSH channel — the server never executes a file it
        // downloaded straight from the CDN.
        $verifiedUpgradeScript = $this->fetchVerifiedUpgradeScript();

        $remoteScriptPath = '/data/xlaunch/source/upgrade.sh';
        $encodedScript = base64_encode($verifiedUpgradeScript);

        remote_process([
            "printf '%s' ".escapeshellarg($encodedScript).' | base64 -d > '.escapeshellarg($remoteScriptPath),
            'chmod +x '.escapeshellarg($remoteScriptPath),
            'bash '.escapeshellarg($remoteScriptPath).' '.
                escapeshellarg($this->latestVersion).' '.
                escapeshellarg($latestHelperImageVersion).' '.
                escapeshellarg($registryUrl),
        ], $this->server);
    }

    /**
     * Download the upgrade script from the CDN and verify it before it may run
     * as root on a server. Fail closed:
     *  - a missing or malformed upgrade.sh.sha256 aborts the update;
     *  - a sha256 mismatch aborts the update;
     *  - with MINISIGN_PUBKEY configured, a valid minisign signature is required;
     *  - MINISIGN_REQUIRE_SIG defaults to true: without a configured key the
     *    update aborts until the operator publishes MINISIGN_PUBKEY, or explicitly
     *    downgrades by setting MINISIGN_REQUIRE_SIG=false (sha256-only mode).
     */
    private function fetchVerifiedUpgradeScript(): string
    {
        $scriptUrl = config('constants.xlaunch.upgrade_script_url');

        $scriptResponse = Http::retry(3, 1000, throw: false)->timeout(30)->get($scriptUrl);
        if (! $scriptResponse->successful() || blank($scriptResponse->body())) {
            throw new \Exception("Failed to download the upgrade script from {$scriptUrl}; update aborted.");
        }
        $script = $scriptResponse->body();

        $checksumResponse = Http::retry(3, 1000, throw: false)->timeout(30)->get($scriptUrl.'.sha256');
        if (! $checksumResponse->successful()) {
            throw new \Exception(
                "The CDN did not publish {$scriptUrl}.sha256; refusing to run an unverifiable upgrade script."
            );
        }
        static::assertSha256Matches($script, $checksumResponse->body(), 'upgrade.sh');

        $pubkey = trim((string) config('constants.xlaunch.minisign_pubkey'));
        $requireSignature = filter_var(config('constants.xlaunch.minisign_require_sig', true), FILTER_VALIDATE_BOOL);

        if ($pubkey === '') {
            if ($requireSignature) {
                throw new \Exception(
                    'Upgrade aborted: MINISIGN_REQUIRE_SIG is enabled (default) but MINISIGN_PUBKEY is not configured. '.
                    'Publish the release signing key in MINISIGN_PUBKEY, or explicitly downgrade by setting MINISIGN_REQUIRE_SIG=false.'
                );
            }
            Log::warning('Running the upgrade script with sha256 verification only; minisign signature enforcement is disabled.', [
                'script_url' => $scriptUrl,
            ]);

            return $script;
        }

        $signatureResponse = Http::retry(3, 1000, throw: false)->timeout(30)->get($scriptUrl.'.minisig');
        if (! $signatureResponse->successful() || blank($signatureResponse->body())) {
            throw new \Exception(
                "The CDN did not publish {$scriptUrl}.minisig; refusing to run an unsigned upgrade script."
            );
        }

        $this->assertMinisignSignatureValid($script, $signatureResponse->body(), $pubkey);

        return $script;
    }

    /**
     * Compare a downloaded artifact against its published checksum file
     * ("<hex digest>  <filename>"). Fail closed on a missing, malformed or
     * mismatching checksum.
     */
    public static function assertSha256Matches(string $content, string $checksumFileContent, string $artifactName): void
    {
        // Checksum files are "<digest>  <name>"; only the digest is authoritative here.
        $expected = strtok(trim((string) $checksumFileContent), " \t\r\n");
        if (! is_string($expected) || preg_match('/^[a-f0-9]{64}$/i', $expected) !== 1) {
            throw new \Exception("The published sha256 checksum for {$artifactName} is malformed; update aborted.");
        }

        if (! hash_equals($expected, hash('sha256', $content))) {
            throw new \Exception("The downloaded {$artifactName} does not match its published sha256 checksum; update aborted.");
        }
    }

    /**
     * Verify a minisign signature with the operator-configured public key.
     * A missing minisign binary or a failed verification is fatal: this runs
     * before a root shell executes the artifact.
     */
    private function assertMinisignSignatureValid(string $content, string $signature, string $pubkey): void
    {
        $minisign = trim((string) shell_exec('command -v minisign 2>/dev/null'));
        if ($minisign === '') {
            throw new \Exception(
                'MINISIGN_PUBKEY is configured but the minisign binary is not available on the control plane; refusing to run an unverified upgrade script.'
            );
        }

        $directory = rtrim(sys_get_temp_dir(), '/').'/xlaunch-upgrade-'.bin2hex(random_bytes(6));
        if (! @mkdir($directory, 0700, true)) {
            throw new \Exception('Failed to create a temporary directory for upgrade script verification.');
        }

        try {
            $artifactPath = $directory.'/upgrade.sh';
            $signaturePath = $directory.'/upgrade.sh.minisig';
            $pubkeyPath = $directory.'/minisign.pub';
            File::put($artifactPath, $content);
            File::put($signaturePath, $signature);
            File::put($pubkeyPath, $pubkey);

            $process = new Process([
                $minisign,
                '-V',
                '-p', $pubkeyPath,
                '-s', $signaturePath,
                '-m', $artifactPath,
            ]);
            $process->setTimeout(60)->run();

            if (! $process->isSuccessful()) {
                throw new \Exception('The upgrade script failed minisign signature verification; update aborted.');
            }
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
