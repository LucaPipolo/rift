<?php

declare(strict_types=1);

namespace App\Config;

use App\Exceptions\ConfigException;
use Symfony\Component\Yaml\Yaml;

/**
 * The settings of the router every project shares unless one pins its own.
 */
final readonly class RouterConfig
{
    public const string DEFAULT_NAME = 'rift-router';

    /**
     * Create a new router config instance.
     *
     * @param  string  $name  The router name shared by its container, network and volumes.
     * @param  string  $image  The Caddy image.
     * @param  string  $admin  The admin API URL.
     * @param  PortBinding  $binding  The host address and ports for web traffic.
     */
    public function __construct(
        public string $name = self::DEFAULT_NAME,
        public string $image = 'caddy:latest',
        public string $admin = 'http://localhost:2019',
        public PortBinding $binding = new PortBinding(),
    ) {}

    /**
     * Get the path of the global rift config file.
     *
     * @return string The config file path.
     */
    public static function path(): string
    {
        $home = getenv('HOME') ?: getenv('USERPROFILE') ?: '.';
        $base = getenv('XDG_CONFIG_HOME') ?: $home . '/.config';

        return $base . '/rift/config.yaml';
    }

    /**
     * Load the router config, falling back to the defaults.
     *
     * @param  string|null  $path  The config file path, or null for the default.
     *
     * @return self The router config.
     *
     * @throws ConfigException
     */
    public static function load(?string $path = null): self
    {
        $path ??= self::path();

        if (! is_file($path)) {
            return new self();
        }

        $data = Yaml::parseFile($path);

        if (! is_array($data)) {
            throw new ConfigException("{$path} must contain a YAML mapping.");
        }

        $router = $data['router'] ?? [];

        if (! is_array($router)) {
            throw new ConfigException("{$path}: `router` must be a mapping.");
        }

        $defaults = new self();

        $name = $router['name'] ?? $defaults->name;
        $image = $router['image'] ?? $defaults->image;
        $admin = $router['admin'] ?? $defaults->admin;

        if (! is_string($name) || ! is_string($image) || ! is_string($admin)) {
            throw new ConfigException("{$path}: router `name`, `image`, and `admin` must be strings.");
        }

        $bind = $router['bind'] ?? $defaults->binding->address;
        $http = $router['http'] ?? $defaults->binding->http;
        $https = $router['https'] ?? $defaults->binding->https;

        // IPv6 is left out: Docker needs it bracketed, and a loopback alias covers the use case.
        if ($bind !== null && (! is_string($bind) || filter_var($bind, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false)) {
            throw new ConfigException("{$path}: router `bind` must be an IPv4 address.");
        }

        if (! self::isPort($http) || ! self::isPort($https)) {
            throw new ConfigException("{$path}: router `http` and `https` must be ports between 1 and 65535.");
        }

        if ($http === $https) {
            throw new ConfigException("{$path}: router `http` and `https` must be different ports.");
        }

        return new self(
            name: $name,
            image: $image,
            admin: rtrim($admin, '/'),
            binding: new PortBinding(
                // 0.0.0.0 is the default every-address binding spelled out, not one address to match.
                address: $bind === '0.0.0.0' ? null : $bind,
                http: $http,
                https: $https,
            ),
        );
    }

    /**
     * Get the router's container name.
     *
     * @return string The container name.
     */
    public function container(): string
    {
        return $this->name;
    }

    /**
     * Get the Docker network checkouts join to be reachable by the router.
     *
     * @return string The network name.
     */
    public function network(): string
    {
        return $this->name;
    }

    /**
     * Get the volume holding the router's certificates.
     *
     * @return string The volume name.
     */
    public function dataVolume(): string
    {
        return "{$this->name}-data";
    }

    /**
     * Get the volume holding the router's autosaved config.
     *
     * @return string The volume name.
     */
    public function configVolume(): string
    {
        return "{$this->name}-config";
    }

    /**
     * Get the filename the router's CA takes in a trust store.
     *
     * @return string The certificate filename.
     */
    public function caCertFilename(): string
    {
        return "{$this->name}-ca.crt";
    }

    /**
     * Get the Origin header rift sends to the admin API.
     *
     * @return string The origin of the admin URL, such as "http://localhost:2019".
     */
    public function adminOrigin(): string
    {
        $scheme = parse_url($this->admin, PHP_URL_SCHEME);

        return (is_string($scheme) ? $scheme : 'http') . '://' . $this->adminHost() . $this->adminPortSuffix();
    }

    /**
     * Get the origins the router's admin API accepts requests from.
     *
     * The localhost and 127.0.0.1 forms are always accepted, so either works by
     * hand whichever one the admin URL names.
     *
     * @return list<string> The hosts with their ports, such as "localhost:2019".
     */
    public function adminOrigins(): array
    {
        $port = $this->adminPortSuffix();

        return array_values(array_unique(['localhost' . $port, '127.0.0.1' . $port, $this->adminHost() . $port]));
    }

    /**
     * Get the config for the router a project pinned, or this one.
     *
     * @param  string|null  $name  The pinned router name, or null.
     *
     * @return self The effective router config.
     */
    public function named(?string $name): self
    {
        if ($name === null || $name === $this->name) {
            return $this;
        }

        return new self(
            name: $name,
            image: $this->image,
            admin: $this->admin,
            binding: $this->binding,
        );
    }

    /**
     * Determine whether a config value is a valid port number.
     *
     * @param  mixed  $value  The config value.
     *
     * @return bool Whether it is an integer between 1 and 65535.
     *
     * @phpstan-assert-if-true int $value
     */
    private static function isPort(mixed $value): bool
    {
        return is_int($value) && $value >= 1 && $value <= 65535;
    }

    /**
     * Get the host the admin URL names.
     *
     * @return string The host, or "localhost" when the URL names none.
     */
    private function adminHost(): string
    {
        $host = parse_url($this->admin, PHP_URL_HOST);

        return is_string($host) ? $host : 'localhost';
    }

    /**
     * Get the port the admin URL names, as it follows a host.
     *
     * @return string The port with its colon, or nothing when the URL names none.
     */
    private function adminPortSuffix(): string
    {
        $port = parse_url($this->admin, PHP_URL_PORT);

        return is_int($port) ? ':' . $port : '';
    }
}
