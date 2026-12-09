<?php

declare(strict_types=1);

use App\Checkout\Checkout;
use App\Checkout\Instance;
use App\Config\ProjectConfig;
use App\Config\RouterConfig;
use App\Contracts\Network;
use App\Docker\ComposeFile;
use App\Docker\Docker;
use App\Env\SystemPortProbe;
use App\Router\CaddyAdmin;
use App\Router\CertificateAuthority;
use App\Router\Router;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Write a Compose file to a scratch directory.
 *
 * @param  string  $yaml  The file contents.
 * @param  string  $name  The filename.
 *
 * @return ComposeFile The compose file.
 */
function composeFileContaining(string $yaml, string $name = 'compose.yaml'): ComposeFile
{
    $path = scratch() . '/' . $name;
    file_put_contents($path, $yaml);

    return new ComposeFile($path);
}

/**
 * Create a main checkout of the `myapp` project rooted at a real directory.
 *
 * @param  string  $root  The checkout root.
 * @param  array<string, mixed>  $config  Overrides for the rift.yaml data.
 *
 * @return Instance The instance.
 */
function myappRootedAt(string $root, array $config = []): Instance
{
    return Instance::make(
        new Checkout(root: $root, commonDir: $root . '/.git', mainRoot: $root, slug: null),
        ProjectConfig::fromArray([
            'name' => 'myapp',
            'domain' => 'myapp.test',
            'app' => ['port' => 80],
            ...$config,
        ]),
        new RouterConfig(),
    );
}

/**
 * Create a router whose admin API is the given client.
 *
 * @param  CaddyAdmin  $admin  The admin API client, usually faked by caddy().
 * @param  RouterConfig  $config  The router's settings.
 * @param  Network|null  $network  This machine's addresses, or null for one holding 127.0.0.2.
 *
 * @return Router The router.
 */
function routerUsingAdmin(CaddyAdmin $admin, RouterConfig $config = new RouterConfig(), ?Network $network = null): Router
{
    $docker = new Docker();

    return new Router(
        $config,
        $admin,
        $docker,
        new CertificateAuthority($config, $docker),
        new SystemPortProbe(),
        $network ?? fakeNetwork(assigned: ['127.0.0.2']),
    );
}

/**
 * Get the port bindings `docker inspect` prints for a router publishing its admin API on every address.
 *
 * This is what `docker run -p 2019:2019` leaves, as when another tool creates
 * a container with the router's name.
 *
 * @return string The bindings as JSON.
 */
function adminOnEveryAddress(): string
{
    return '{"2019/tcp":[{"HostIp":"","HostPort":"2019"}],"80/tcp":[{"HostIp":"","HostPort":"80"}]}' . "\n";
}

/**
 * Fake the admin API of a router from before rift enforced the Origin header.
 *
 * Like Caddy's default config, it refuses any request carrying an Origin and
 * otherwise answers as caddy() does.
 *
 * @param  array<string, mixed>  $state  Responses keyed by config path.
 *
 * @return CaddyAdmin The admin API client.
 */
function caddyBeforeOriginCheck(array $state): CaddyAdmin
{
    // Registered first, so it answers before caddy()'s fake; null falls through to it.
    Http::fake(fn (Request $request): ?PromiseInterface => $request->hasHeader('Origin') ? Http::response('', 403) : null);

    return caddy($state);
}

/**
 * Get the process answer showing the router was started with rift's hardened admin API, for fakes.
 *
 * The pattern matches only `docker inspect` of the label, not the `docker run`
 * that sets it, so a fake for a failing run still applies.
 *
 * @param  string  $origins  The origins the label records, comma separated.
 *
 * @return array<string, string> The answer keyed by command pattern.
 */
function hardenedAdminLabel(string $origins = 'localhost:2019,127.0.0.1:2019'): array
{
    return ['*Labels*dev.rift.admin*' => $origins . "\n"];
}

/**
 * Write the record of a root rift trusted for a router, as trusting it would.
 *
 * Call after the global config moved to a scratch directory, since records
 * live beside it.
 *
 * @param  string  $fingerprint  The root's SHA-256 fingerprint.
 * @param  string  $router  The router the root was trusted for.
 *
 * @return string The recorded copy's path.
 */
function recordTrustedRoot(string $fingerprint, string $router = 'rift-router'): string
{
    $directory = dirname(RouterConfig::path()) . '/trusted/' . $router;

    if (! is_dir($directory)) {
        mkdir($directory, 0o777, true);
    }

    file_put_contents("{$directory}/{$fingerprint}.crt", "root {$fingerprint}\n");

    return "{$directory}/{$fingerprint}.crt";
}

/**
 * Point the global rift config at a fresh scratch directory.
 *
 * @return string The directory XDG_CONFIG_HOME now names.
 */
function scratchConfigHome(): string
{
    $home = scratch() . '/config';

    putenv('XDG_CONFIG_HOME=' . $home);

    return $home;
}

/**
 * Create the default router's certificate authority for an operating system.
 *
 * The global config is moved to a scratch directory first, so the local copy
 * of the certificate never touches the real ~/.config/rift.
 *
 * @param  string  $os  The operating system family.
 * @param  string|null  $linuxTrustDirectory  The Linux trust store, or null for a scratch directory.
 *
 * @return CertificateAuthority The certificate authority.
 */
function certificateAuthorityOn(string $os, ?string $linuxTrustDirectory = null): CertificateAuthority
{
    scratchConfigHome();

    return new CertificateAuthority(new RouterConfig(), new Docker(), $os, $linuxTrustDirectory ?? scratch());
}
