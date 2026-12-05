<?php

use App\Actions\Server\UpdateXlaunch;
use App\Jobs\CheckForUpdatesJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

// The CDN update chain (versions.json here; upgrade.sh, compose files and the
// service-templates bundle elsewhere) must refuse artifacts that do not match
// their published sha256 checksum. Checksum files follow the sha256sum -c
// format: "<hex digest>  <filename>".

beforeEach(function () {
    config([
        'cache.default' => 'array',
        'constants.xlaunch.self_hosted' => true, // the update chain is self-hosted only
        'constants.xlaunch.versions_url' => 'https://cdn.example.test/xlaunch/versions.json',
    ]);

    seedInstanceSettings();

    // The job writes the merged version state back to versions.json in the repo
    // root; snapshot and restore it so tests never leave the tree dirty.
    $this->versionsFilePath = base_path('versions.json');
    $this->originalVersionsJson = file_exists($this->versionsFilePath)
        ? file_get_contents($this->versionsFilePath)
        : null;
});

afterEach(function () {
    if ($this->originalVersionsJson !== null) {
        file_put_contents($this->versionsFilePath, $this->originalVersionsJson);
    }
});

function cdnVersionsPayload(): array
{
    return [
        'xlaunch' => [
            'v4' => ['version' => '4.4.99'],
            'sentinel' => ['version' => '1.0.1'],
        ],
    ];
}

function fakeCdnVersionsResponse(?string $checksum): void
{
    $payload = json_encode(cdnVersionsPayload());

    Http::fake([
        'https://cdn.example.test/xlaunch/versions.json' => Http::response($payload, 200),
        'https://cdn.example.test/xlaunch/versions.json.sha256' => $checksum === null
            ? Http::response('not found', 404)
            : Http::response($checksum."\n", 200),
    ]);
}

test('assertSha256Matches accepts a matching checksum file', function () {
    $content = 'artifact-body';
    $checksum = hash('sha256', $content).'  artifact.sh';

    UpdateXlaunch::assertSha256Matches($content, $checksum, 'upgrade.sh');

    expect(true)->toBeTrue();
});

test('assertSha256Matches rejects a mismatching checksum', function () {
    $checksum = str_repeat('a', 64).'  upgrade.sh';

    expect(fn () => UpdateXlaunch::assertSha256Matches('artifact-body', $checksum, 'upgrade.sh'))
        ->toThrow(Exception::class, 'does not match its published sha256 checksum');
});

test('assertSha256Matches rejects a malformed checksum file', function () {
    expect(fn () => UpdateXlaunch::assertSha256Matches('artifact-body', 'not-a-checksum', 'upgrade.sh'))
        ->toThrow(Exception::class, 'malformed')
        ->and(fn () => UpdateXlaunch::assertSha256Matches('artifact-body', '', 'upgrade.sh'))
        ->toThrow(Exception::class, 'malformed');
});

test('check for updates job refuses a versions.json with a bad checksum', function () {
    $before = file_get_contents($this->versionsFilePath);

    // Checksum published by the CDN does not match the served body.
    fakeCdnVersionsResponse(str_repeat('0', 64).'  versions.json');

    Bus::fake();
    (new CheckForUpdatesJob)->handle();

    // Fail closed: the local version state must not be touched.
    expect(file_get_contents($this->versionsFilePath))->toBe($before);
});

test('check for updates job accepts a versions.json with a valid checksum', function () {
    fakeCdnVersionsResponse(hash('sha256', json_encode(cdnVersionsPayload())).'  versions.json');

    Bus::fake();
    (new CheckForUpdatesJob)->handle();

    $written = json_decode(file_get_contents($this->versionsFilePath), true);

    expect(data_get($written, 'xlaunch.v4.version'))->toBe('4.4.99');
});

test('check for updates job proceeds when no checksum is published yet', function () {
    fakeCdnVersionsResponse(null);

    Bus::fake();
    (new CheckForUpdatesJob)->handle();

    $written = json_decode(file_get_contents($this->versionsFilePath), true);

    expect(data_get($written, 'xlaunch.v4.version'))->toBe('4.4.99');
});
