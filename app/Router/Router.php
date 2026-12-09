<?php

declare(strict_types=1);

namespace App\Router;

use App\Checkout\Instance;
use App\Config\PortBinding;
use App\Config\RouterConfig;
use App\Contracts\Network;
use App\Contracts\PortProbe;
use App\Docker\Docker;
use App\Exceptions\AddressNotAssignedException;
use App\Exceptions\PortConflictException;
use App\Exceptions\RouterException;

/**
 * The Caddy container every project on this machine routes through.
 */
final readonly class Router
{
    private const string BINDING_LABEL = 'dev.rift.binding';

    private const string ADMIN_LABEL = 'dev.rift.admin';

    private const string CONFIG_VARIABLE = 'RIFT_CADDY_CONFIG';

    private const string CONFIG_FILE = '/etc/caddy/rift.json';

    private const string ADMIN_ADDRESS = '127.0.0.1';

    private const int ADMIN_PORT = 2019;

    /**
     * Create a new router instance.
     *
     * @param  RouterConfig  $config  The router's settings.
     * @param  CaddyAdmin  $admin  The admin API client.
     * @param  Docker  $docker  The Docker client.
     * @param  CertificateAuthority  $ca  The router's certificate authority.
     * @param  PortProbe  $probe  The host port probe.
     * @param  Network  $network  This machine's addresses.
     */
    public function __construct(
        public RouterConfig $config,
        public CaddyAdmin $admin,
        public Docker $docker,
        public CertificateAuthority $ca,
        public PortProbe $probe,
        public Network $network,
    ) {}

    /**
     * Create a router for a config.
     *
     * @param  RouterConfig  $config  The router's settings.
     *
     * @return self The router.
     */
    public static function for(RouterConfig $config): self
    {
        $docker = new Docker();

        return new self(
            config: $config,
            admin: new CaddyAdmin($config),
            docker: $docker,
            // Resolved from the container so tests can stand in for the OS and trust store.
            ca: app(CertificateAuthority::class, ['router' => $config, 'docker' => $docker]),
            probe: app(PortProbe::class),
            network: app(Network::class),
        );
    }

    /**
     * Determine whether the router container is running.
     *
     * @return bool Whether it is running.
     */
    public function isRunning(): bool
    {
        return $this->docker->containerRunning($this->config->container());
    }

    /**
     * Get the container or process other than the router that holds its web ports, if any.
     *
     * @return PortHolder|null The blocking container or process, or null.
     */
    public function blocker(): ?PortHolder
    {
        return $this->isRunning() ? null : $this->portHolder();
    }

    /**
     * Create the router network unless it exists.
     *
     * @return bool Whether the network was created.
     *
     * @throws RouterException
     */
    public function ensureNetwork(): bool
    {
        if ($this->docker->networkExists($this->config->network())) {
            return false;
        }

        return $this->docker->createNetwork($this->config->network())
            ?: throw new RouterException("Could not create the {$this->config->network()} network.");
    }

    /**
     * Start the router unless it is already running with its admin API locked down.
     *
     * A running router whose admin API is open beyond this machine, or was not
     * started with rift's Origin check, is replaced, which drops the routes
     * other checkouts registered with it.
     *
     * @return bool Whether a router was started.
     *
     * @throws AddressNotAssignedException
     * @throws PortConflictException
     * @throws RouterException
     */
    public function ensureRunning(): bool
    {
        if ($this->isRunning()) {
            if ($this->isLockedDown()) {
                return false;
            }

            // Taken down before anything else is checked, so an open admin API
            // never outlives a start that fails.
            if (! $this->docker->removeContainer($this->config->container())) {
                throw new RouterException(
                    "Could not remove {$this->config->container()}, which exposes its admin API. "
                    . "Remove it with `docker rm -f {$this->config->container()}`, then try again."
                );
            }
        }

        $address = $this->config->binding->address;

        // Docker only says "cannot assign requested address" when an alias is missing.
        if ($address !== null && ! $this->network->hasAddress($address)) {
            throw new AddressNotAssignedException($address, $this->network->howToAssign($address));
        }

        if (($blocker = $this->portHolder()) !== null) {
            throw new PortConflictException($blocker, $this->config->binding);
        }

        $started = match (true) {
            ! $this->docker->containerExists($this->config->container()) => $this->docker->runContainer($this->runArguments()),
            $this->isStale() || ! $this->isLockedDown() => $this->recreate(),
            default => $this->docker->startContainer($this->config->container()),
        };

        if (! $started) {
            throw new RouterException('Could not start the router.');
        }

        if (! $this->admin->waitUntilReachable()) {
            throw new RouterException('The router started but its admin API never answered.');
        }

        return true;
    }

    /**
     * Stop the router container.
     *
     * @return bool Whether it stopped.
     */
    public function stop(): bool
    {
        return $this->docker->stopContainer($this->config->container());
    }

    /**
     * Register a checkout's route, or update its hosts if they changed.
     *
     * @param  Instance  $instance  The checkout to register.
     *
     * @return bool Whether the router's config changed.
     */
    public function register(Instance $instance): bool
    {
        $id = $instance->routeId();
        $hosts = $instance->hosts();

        if (! $this->admin->hasRoute($id)) {
            $this->admin->registerRoute(id: $id, hosts: $hosts, upstream: $instance->upstream());

            return true;
        }

        if ($this->admin->routeHosts($id) !== $hosts) {
            $this->admin->updateRouteHosts($id, $hosts);

            return true;
        }

        return false;
    }

    /**
     * Remove a checkout's route, leaving every sibling serving.
     *
     * @param  Instance  $instance  The checkout to deregister.
     *
     * @return bool Whether a route was removed.
     */
    public function deregister(Instance $instance): bool
    {
        if (! $this->isRunning() || ! $this->admin->hasRoute($instance->routeId())) {
            return false;
        }

        $this->admin->deregisterRoute($instance->routeId());

        return true;
    }

    /**
     * Determine whether the router container was created with another port binding.
     *
     * Docker cannot change a container's published ports, so a stale one has to
     * be recreated. Containers from before the binding was configurable carry no
     * label, and were created with the default one.
     *
     * @return bool Whether the container must be recreated to apply the config.
     */
    public function isStale(): bool
    {
        $created = $this->docker->containerLabel($this->config->container(), self::BINDING_LABEL)
            ?? new PortBinding()->label();

        return $created !== $this->config->binding->label();
    }

    /**
     * Get the addresses beyond this machine the router container publishes its admin API on.
     *
     * Caddy's admin API has no authentication, so any of them lets the network
     * rewrite the router's config and reach its certificate authority.
     *
     * @return list<string> The addresses, empty when the admin API stays on this machine.
     */
    public function exposedAdminAddresses(): array
    {
        return array_values(array_diff(
            $this->docker->publishedAddresses($this->config->container(), self::ADMIN_PORT),
            [self::ADMIN_ADDRESS],
        ));
    }

    /**
     * Determine whether the router container starts with rift's hardened admin API for the configured origins.
     *
     * Containers from before rift enforced the Origin header carry no label, and
     * one started for another admin URL would refuse the Origin rift now sends.
     *
     * @return bool Whether the container carries the current admin settings.
     */
    public function adminIsHardened(): bool
    {
        return $this->docker->containerLabel($this->config->container(), self::ADMIN_LABEL) === $this->adminLabel();
    }

    /**
     * Determine whether the router container keeps its admin API to this machine and to rift.
     *
     * We decided to check the container rather than trust its name, because
     * another tool can create a container with the same name.
     *
     * @return bool Whether rift may keep using the container as it is.
     */
    private function isLockedDown(): bool
    {
        return $this->exposedAdminAddresses() === [] && $this->adminIsHardened();
    }

    /**
     * Get the value a router container is labelled with to record its admin settings.
     *
     * @return string The origins the admin API accepts, comma separated.
     */
    private function adminLabel(): string
    {
        return implode(',', $this->config->adminOrigins());
    }

    /**
     * Remove the router container and create it again from the config.
     *
     * Certificates and the autosaved config live in volumes, so they survive.
     *
     * @return bool Whether the new container started.
     */
    private function recreate(): bool
    {
        return $this->docker->removeContainer($this->config->container())
            && $this->docker->runContainer($this->runArguments());
    }

    /**
     * Find what holds the web ports: a container first, then any process on the host.
     *
     * Docker only knows its own containers, so web servers such as Valet's nginx
     * or a Podman container are only found through the host probe.
     *
     * @return PortHolder|null The holder, or null when the ports are free or held by the router.
     */
    private function portHolder(): ?PortHolder
    {
        $binding = $this->config->binding;
        $container = $this->docker->portHolder($binding);

        if ($container !== null) {
            return $container === $this->config->container() ? null : new PortHolder($container);
        }

        foreach ($binding->ports() as $port) {
            if (($process = $this->probe->listener($port, $binding->address)) !== null) {
                return new PortHolder($process, onHost: true);
            }
        }

        return null;
    }

    /**
     * Get the `docker run` arguments that create the router container.
     *
     * We decided to write the base config from the container's own command on
     * every start, rather than load it through the admin API or resume Caddy's
     * autosave, because a restart or reboot would otherwise bring back the
     * image's default config, or an autosave from before the Origin check.
     *
     * @return list<string> The arguments.
     */
    private function runArguments(): array
    {
        // Caddy keeps listening on 80 and 443 inside the container; only the host side moves.
        $binding = $this->config->binding;

        return [
            '--name', $this->config->container(),
            '--network', $this->config->network(),
            '--restart', 'unless-stopped',
            '--label', self::BINDING_LABEL . '=' . $binding->label(),
            '--label', self::ADMIN_LABEL . '=' . $this->adminLabel(),
            '-p', $binding->publish($binding->http) . ':80',
            '-p', $binding->publish($binding->https) . ':443',
            '-p', $binding->publish($binding->https) . ':443/udp',
            // The admin API has no authentication, so it never leaves this machine.
            '-p', self::ADMIN_ADDRESS . ':' . self::ADMIN_PORT . ':' . self::ADMIN_PORT,
            '-v', $this->config->dataVolume() . ':/data',
            '-v', $this->config->configVolume() . ':/config',
            '-e', 'CADDY_ADMIN=0.0.0.0:2019',
            '-e', self::CONFIG_VARIABLE . '=' . json_encode($this->admin->baseConfig(), JSON_THROW_ON_ERROR),
            '--entrypoint', 'sh',
            $this->config->image,
            '-c', sprintf(
                'printf %%s "$%s" > %s && exec caddy run --config %s',
                self::CONFIG_VARIABLE,
                self::CONFIG_FILE,
                self::CONFIG_FILE,
            ),
        ];
    }
}
