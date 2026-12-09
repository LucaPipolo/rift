<?php

declare(strict_types=1);

namespace App\Router;

use App\Config\RouterConfig;
use App\Docker\Docker;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Symfony\Component\Process\Process as SymfonyProcess;

/**
 * The router's local certificate authority and the system trust store.
 */
final readonly class CertificateAuthority
{
    private const string IN_CONTAINER = '/data/caddy/pki/authorities/local/root.crt';

    private const string KEYCHAIN = '/Library/Keychains/System.keychain';

    // Every Caddy CA is issued under this name, whichever router or tool started it.
    private const string CADDY_ROOT_NAME = 'Caddy Local Authority';

    /**
     * Create a new certificate authority instance.
     *
     * @param  RouterConfig  $router  The router whose CA this is.
     * @param  Docker  $docker  The Docker client.
     * @param  string  $os  The operating system family, as PHP_OS_FAMILY reports it.
     * @param  string  $linuxTrustDirectory  Where Linux keeps trusted CA certificates.
     */
    public function __construct(
        private RouterConfig $router,
        private Docker $docker,
        private string $os = PHP_OS_FAMILY,
        private string $linuxTrustDirectory = '/usr/local/share/ca-certificates',
    ) {}

    /**
     * Get the path of rift's local copy of the root certificate.
     *
     * The copy sits beside the config, not in a temp directory, so trust can be
     * checked while the router is stopped.
     *
     * @return string The certificate path.
     */
    public function path(): string
    {
        $directory = dirname(RouterConfig::path());

        if (! is_dir($directory)) {
            @mkdir($directory, 0o755, true);
        }

        return $directory . '/' . $this->router->caCertFilename();
    }

    /**
     * Wait for Caddy to issue its CA, which it does lazily on first start.
     *
     * @param  int  $seconds  How long to wait.
     *
     * @return bool Whether the CA appeared in time.
     */
    public function waitUntilIssued(int $seconds = 15): bool
    {
        for ($attempt = 0; $attempt < $seconds; $attempt++) {
            if ($this->docker->fileExistsIn($this->router->container(), self::IN_CONTAINER)) {
                return true;
            }

            Sleep::sleep(1);
        }

        return false;
    }

    /**
     * Copy the root certificate out of the router.
     *
     * @return bool Whether the copy succeeded.
     */
    public function extract(): bool
    {
        return $this->docker->copyFrom($this->router->container(), self::IN_CONTAINER, $this->path());
    }

    /**
     * Get the SHA-256 fingerprint of the local copy of the root certificate.
     *
     * @return string|null The fingerprint in upper case without colons, or null when unreadable.
     */
    public function fingerprint(): ?string
    {
        if (! is_file($this->path())) {
            return null;
        }

        $result = Process::run([
            'openssl', 'x509', '-in', $this->path(), '-noout', '-fingerprint', '-sha256',
        ]);

        if (! $result->successful()) {
            return null;
        }

        $parts = explode('=', trim($result->output()), 2);

        return isset($parts[1]) ? strtoupper(str_replace(':', '', $parts[1])) : null;
    }

    /**
     * Determine whether this exact CA is already trusted.
     *
     * Matched by fingerprint, because every Caddy CA shares the name
     * "Caddy Local Authority".
     *
     * @return bool Whether the CA is trusted.
     */
    public function isTrusted(): bool
    {
        $fingerprint = $this->fingerprint();

        if ($fingerprint === null) {
            return false;
        }

        if ($this->onMac()) {
            return in_array($fingerprint, $this->keychainFingerprints() ?? [], true);
        }

        $installed = $this->linuxTrustPath();

        return is_file($installed)
            && file_get_contents($installed) === file_get_contents($this->path());
    }

    /**
     * Add the CA to the system trust store, which requires sudo, then remove the roots it replaces.
     *
     * We decided to remove only the roots rift recorded for this router, and only
     * after the new one is trusted, so a root another tool trusted is never touched
     * and a failed step never leaves the router without one. A root that cannot be
     * removed keeps its record and is tried again the next time.
     *
     * @return bool Whether the CA was trusted.
     */
    public function trust(): bool
    {
        if (! $this->add()) {
            return false;
        }

        $fingerprint = $this->fingerprint();

        if ($fingerprint !== null) {
            $this->record($fingerprint);
            $this->removeSuperseded($fingerprint);
        }

        return true;
    }

    /**
     * Record the local copy as a root trusted for this router, so it is removed once the router's CA changes.
     *
     * Called when the CA is found already trusted, which also adopts a root
     * trusted before rift kept records.
     *
     * @return void
     */
    public function remember(): void
    {
        $fingerprint = $this->fingerprint();

        if ($fingerprint !== null) {
            $this->record($fingerprint);
        }
    }

    /**
     * Get the Caddy roots in the System keychain that rift cannot account for.
     *
     * Accounted for are this router's current root and the roots recorded for
     * other routers, so a root of this router that could not be removed shows
     * here too. Linux keeps one file per router, so it has none to report.
     *
     * @return list<string> Their SHA-256 fingerprints in upper case.
     */
    public function unaccountedRoots(): array
    {
        if (! $this->onMac()) {
            return [];
        }

        $accounted = array_filter([$this->fingerprint()]);

        foreach (glob($this->recordsDirectory() . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
            if (basename($directory) !== $this->router->name) {
                $accounted = [...$accounted, ...array_keys($this->records(basename($directory)))];
            }
        }

        return array_values(array_diff($this->keychainFingerprints(self::CADDY_ROOT_NAME) ?? [], $accounted));
    }

    /**
     * Cache the sudo credential up front so no later step prompts for it.
     *
     * @param  string  $prompt  The password prompt.
     *
     * @return bool Whether sudo was granted.
     */
    public function primeSudo(string $prompt): bool
    {
        // Without a terminal sudo cannot prompt and fails on its own, which is
        // reported as a refusal rather than as a crash.
        return Process::forever()
            ->tty(SymfonyProcess::isTtySupported())
            ->run(['sudo', '-v', '-p', $prompt])
            ->successful();
    }

    /**
     * Determine whether rift is running on macOS.
     *
     * @return bool Whether the OS is macOS.
     */
    public function onMac(): bool
    {
        return $this->os === 'Darwin';
    }

    /**
     * Add the local copy to the system trust store.
     *
     * @return bool Whether it was added.
     */
    private function add(): bool
    {
        if ($this->onMac()) {
            return Process::run([
                'sudo', 'security', 'add-trusted-cert', '-d', '-r', 'trustRoot',
                '-k', self::KEYCHAIN, $this->path(),
            ])->successful();
        }

        return Process::run(['sudo', 'cp', $this->path(), $this->linuxTrustPath()])->successful()
            && Process::run(['sudo', 'update-ca-certificates'])->successful();
    }

    /**
     * Keep a copy of the local copy as a root trusted for this router.
     *
     * A copy rather than the fingerprint alone, because removing the root's
     * trust settings needs the certificate after the local copy has moved on.
     *
     * @param  string  $fingerprint  The local copy's fingerprint.
     *
     * @return void
     */
    private function record(string $fingerprint): void
    {
        $directory = $this->recordsDirectory() . '/' . $this->router->name;

        if (! is_dir($directory)) {
            @mkdir($directory, 0o755, true);
        }

        @copy($this->path(), "{$directory}/{$fingerprint}.crt");
    }

    /**
     * Remove the roots recorded for this router other than the current one.
     *
     * @param  string  $current  The fingerprint of the root just trusted.
     *
     * @return void
     */
    private function removeSuperseded(string $current): void
    {
        foreach ($this->records($this->router->name) as $fingerprint => $file) {
            if ($fingerprint !== $current && $this->untrust($fingerprint, $file)) {
                @unlink($file);
            }
        }
    }

    /**
     * Take a recorded root out of the system trust store.
     *
     * @param  string  $fingerprint  The root's fingerprint.
     * @param  string  $file  The recorded copy of the root.
     *
     * @return bool Whether the root is gone, so its record can go too.
     */
    private function untrust(string $fingerprint, string $file): bool
    {
        // Linux keeps one file per router, which trusting the new root overwrote.
        if (! $this->onMac()) {
            return true;
        }

        // The trust settings may already be gone, which is no reason to keep the certificate.
        Process::run(['sudo', 'security', 'remove-trusted-cert', '-d', $file]);

        if (Process::run(['sudo', 'security', 'delete-certificate', '-Z', $fingerprint, self::KEYCHAIN])->successful()) {
            return true;
        }

        $held = $this->keychainFingerprints();

        return $held !== null && ! in_array($fingerprint, $held, true);
    }

    /**
     * Get the roots rift recorded as trusted for a router.
     *
     * @param  string  $router  The router name.
     *
     * @return array<string, string> The recorded copies keyed by fingerprint in upper case.
     */
    private function records(string $router): array
    {
        $records = [];

        foreach (glob($this->recordsDirectory() . "/{$router}/*.crt") ?: [] as $file) {
            $records[strtoupper(basename($file, '.crt'))] = $file;
        }

        return $records;
    }

    /**
     * Get the directory rift records the roots it trusted in, one directory per router.
     *
     * @return string The directory path.
     */
    private function recordsDirectory(): string
    {
        return dirname(RouterConfig::path()) . '/trusted';
    }

    /**
     * Get the SHA-256 fingerprints of the certificates in the System keychain.
     *
     * @param  string|null  $name  Only certificates whose name contains this, or null for every one.
     *
     * @return list<string>|null The fingerprints in upper case, or null when the keychain cannot be searched.
     */
    private function keychainFingerprints(?string $name = null): ?array
    {
        $result = Process::run([
            'security', 'find-certificate', '-a',
            ...($name === null ? [] : ['-c', $name]),
            '-Z', self::KEYCHAIN,
        ]);

        if (! $result->successful()) {
            return null;
        }

        preg_match_all('/SHA-256 hash: ([0-9A-F]+)/i', $result->output(), $matches);

        return array_map(strtoupper(...), $matches[1]);
    }

    /**
     * Get the path the CA is installed at in a Linux trust store.
     *
     * @return string The certificate path.
     */
    private function linuxTrustPath(): string
    {
        return $this->linuxTrustDirectory . '/' . $this->router->caCertFilename();
    }
}
