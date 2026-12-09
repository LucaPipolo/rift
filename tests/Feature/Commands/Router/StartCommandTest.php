<?php

declare(strict_types=1);

use App\Contracts\Network;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

describe('when Docker is not running', function (): void {
    beforeEach(function (): void {
        host(project(), ['*docker*info*' => Process::result(exitCode: 1)]);
    });

    it('explains that rift needs a running Docker daemon', function (): void {
        artisan('router:start')
            ->expectsOutputToContain('rift needs a running Docker daemon and could not reach one.');
    });

    it('exits with failure', function (): void {
        artisan('router:start')->assertExitCode(1);
    });
});

describe('when the router is already running', function (): void {
    beforeEach(function (): void {
        host(project());
        routerServing([]);
    });

    it('opens with the router name', function (): void {
        artisan('router:start')->expectsOutputToContain('rift-router');
    });

    it('leaves the existing network alone', function (): void {
        artisan('router:start')->expectsOutputToContain('already exists');
    });

    it('leaves the running router alone', function (): void {
        artisan('router:start')->expectsOutputToContain('already running');
    });

    it('leaves the loaded config alone', function (): void {
        artisan('router:start')->expectsOutputToContain('already loaded');
    });

    it('says the router is running', function (): void {
        artisan('router:start')->expectsOutputToContain('✓  running');
    });

    it('exits with success', function (): void {
        artisan('router:start')->assertExitCode(0);
    });
});

describe('when the running router publishes its admin API beyond this machine', function (): void {
    beforeEach(function (): void {
        host(project(), ['*PortBindings*' => adminOnEveryAddress()]);
        routerServing([]);
    });

    it('replaces the running router with one of its own', function (): void {
        artisan('router:start')->run();

        Process::assertRan(fn (PendingProcess $process): bool => $process->command === ['docker', 'rm', '-f', 'rift-router']);
        Process::assertRan(fn (PendingProcess $process): bool => array_slice((array) $process->command, 0, 5)
            === ['docker', 'run', '-d', '--name', 'rift-router']);
    });

    it('marks the start step as a replacement', function (): void {
        artisan('router:start')->expectsOutputToContain('replaced');
    });

    it('says the routes other checkouts registered were dropped', function (): void {
        artisan('router:start')->expectsOutputToContain('were dropped: run rift up in each one you want served again.');
    });

    it('exits with success', function (): void {
        artisan('router:start')->assertExitCode(0);
    });
});

describe('when the running router was started without the current admin settings', function (): void {
    beforeEach(function (): void {
        host(project(), ['*Labels*dev.rift.admin*' => '']);
        routerServing([]);
    });

    it('replaces the running router with a hardened one', function (): void {
        artisan('router:start')->run();

        Process::assertRan(fn (PendingProcess $process): bool => $process->command === ['docker', 'rm', '-f', 'rift-router']);
        Process::assertRan(fn (PendingProcess $process): bool => in_array(
            'dev.rift.admin=localhost:2019,127.0.0.1:2019',
            (array) $process->command,
            true,
        ));
    });

    it('says the routes other checkouts registered were dropped', function (): void {
        artisan('router:start')->expectsOutputToContain('were dropped: run rift up in each one you want served again.');
    });
});

describe('when a running router with an exposed admin API cannot be removed', function (): void {
    beforeEach(function (): void {
        host(project(), ['*PortBindings*' => adminOnEveryAddress(), "'docker' 'rm'*" => Process::result(exitCode: 1)]);
        routerServing([]);
    });

    it('says how to remove it by hand', function (): void {
        artisan('router:start')->expectsOutputToContain('Remove it with `docker rm -f rift-router`, then try again.');
    });

    it('does not say the routes were dropped', function (): void {
        artisan('router:start')->doesntExpectOutputToContain('were dropped');
    });

    it('exits with failure', function (): void {
        artisan('router:start')->assertExitCode(1);
    });
});

describe('when the router network is missing', function (): void {
    beforeEach(function (): void {
        host(project(), ['*network*ls*' => '']);
        routerServing([]);
    });

    it('creates the router network', function (): void {
        artisan('router:start')->run();

        Process::assertRan(fn (PendingProcess $process): bool => $process->command === ['docker', 'network', 'create', 'rift-router']);
    });

    it('exits with success', function (): void {
        artisan('router:start')->assertExitCode(0);
    });
});

describe('when the router network cannot be created', function (): void {
    beforeEach(function (): void {
        host(project(), ['*network*ls*' => '', '*network*create*' => Process::result(exitCode: 1)]);
        routerServing([]);
    });

    it('says the network could not be created', function (): void {
        artisan('router:start')->expectsOutputToContain('Could not create the rift-router network.');
    });

    it('does not say the router is running', function (): void {
        artisan('router:start')->doesntExpectOutputToContain('✓  running');
    });

    it('exits with failure', function (): void {
        artisan('router:start')->assertExitCode(1);
    });
});

describe('when the router has never been created', function (): void {
    beforeEach(function (): void {
        host(project(), ['*docker*ps*' => '']);
        caddy([]);
    });

    it('runs a new router container', function (): void {
        artisan('router:start')->run();

        Process::assertRan(fn (PendingProcess $process): bool => array_slice((array) $process->command, 0, 5)
            === ['docker', 'run', '-d', '--name', 'rift-router']);
    });

    it('loads the base server config', function (): void {
        artisan('router:start')->run();

        expect(caddyWrites()[0]['path'])->toBe('/load');
    });

    it('exits with success', function (): void {
        artisan('router:start')->assertExitCode(0);
    });
});

describe('when the router container is stopped', function (): void {
    beforeEach(function (): void {
        host(project(), ["*docker*'ps' '-a'*" => "rift-router\n", '*docker*ps*' => '']);
        caddy([]);
    });

    it('starts the existing router container', function (): void {
        artisan('router:start')->run();

        Process::assertRan(fn (PendingProcess $process): bool => $process->command === ['docker', 'start', 'rift-router']);
    });

    it('does not create a second router container', function (): void {
        artisan('router:start')->run();

        Process::assertNotRan(fn (PendingProcess $process): bool => ($process->command[1] ?? null) === 'run');
    });
});

describe('when another container holds ports 80 and 443', function (): void {
    beforeEach(function (): void {
        host(project(), ['*Ports*' => "traefik\t0.0.0.0:80->80/tcp\n", '*docker*ps*' => '']);
        caddy([]);
    });

    it('marks the start step as blocked by the ports', function (): void {
        artisan('router:start')->expectsOutputToContain('ports 80/443 in use');
    });

    it('names the container holding the ports', function (): void {
        artisan('router:start')->expectsOutputToContain('traefik already holds ports 80 and 443,');
    });

    it('shows how to stop the container holding the ports', function (): void {
        artisan('router:start')->expectsOutputToContain('docker stop traefik');
    });

    it('does not load the router config', function (): void {
        artisan('router:start')->doesntExpectOutputToContain('Loading router config');
    });

    it('exits with failure', function (): void {
        artisan('router:start')->assertExitCode(1);
    });
});

describe('when a host process holds ports 80 and 443', function (): void {
    beforeEach(function (): void {
        host(project(), ['*lsof*' => "p123\ncnginx\n", '*docker*ps*' => '']);
        caddy([]);
    });

    it('names the process holding the ports', function (): void {
        artisan('router:start')->expectsOutputToContain('nginx already holds ports 80 and 443,');
    });

    it('does not suggest docker stop for a host process', function (): void {
        artisan('router:start')->doesntExpectOutputToContain('docker stop');
    });

    it('does not create the router container', function (): void {
        artisan('router:start')->run();

        Process::assertNotRan(fn (PendingProcess $process): bool => ($process->command[1] ?? null) === 'run');
    });

    it('exits with failure', function (): void {
        artisan('router:start')->assertExitCode(1);
    });
});

describe('when another container holds the configured router ports', function (): void {
    beforeEach(function (): void {
        // project() points XDG_CONFIG_HOME at its own .config directory.
        $root = project();
        mkdir($root . '/.config/rift', 0o777, true);
        file_put_contents($root . '/.config/rift/config.yaml', "router:\n  http: 8080\n  https: 8443\n");

        host($root, ['*Ports*' => "traefik\t0.0.0.0:8443->443/tcp\n", '*docker*ps*' => '']);
        caddy([]);
    });

    it('marks the start step as blocked by the configured ports', function (): void {
        artisan('router:start')->expectsOutputToContain('ports 8080/8443 in use');
    });

    it('names the configured ports in the notice', function (): void {
        artisan('router:start')->expectsOutputToContain('traefik already holds ports 8080 and 8443,');
    });
});

describe('when the bind address is not assigned to this machine', function (): void {
    beforeEach(function (): void {
        $root = project();
        mkdir($root . '/.config/rift', 0o777, true);
        file_put_contents($root . '/.config/rift/config.yaml', "router:\n  bind: 127.0.0.2\n");
        app()->instance(Network::class, fakeNetwork());

        host($root, ['*docker*ps*' => '']);
        caddy([]);
    });

    it('marks the start step as blocked by the address', function (): void {
        artisan('router:start')->expectsOutputToContain('127.0.0.2 not assigned');
    });

    it('shows how to assign the address', function (): void {
        artisan('router:start')->expectsOutputToContain('so the router cannot listen on it. Assign 127.0.0.2.');
    });

    it('does not create the router container', function (): void {
        artisan('router:start')->run();

        Process::assertNotRan(fn (PendingProcess $process): bool => ($process->command[1] ?? null) === 'run');
    });

    it('exits with failure', function (): void {
        artisan('router:start')->assertExitCode(1);
    });
});

describe('when the router container fails to start', function (): void {
    beforeEach(function (): void {
        host(project(), ["*docker*'run'*" => Process::result(exitCode: 1), '*docker*ps*' => '']);
        caddy([]);
    });

    it('says the router could not start', function (): void {
        artisan('router:start')->expectsOutputToContain('Could not start the router.');
    });

    it('does not report a port conflict', function (): void {
        artisan('router:start')->doesntExpectOutputToContain('already holds ports 80 and 443');
    });

    it('exits with failure', function (): void {
        artisan('router:start')->assertExitCode(1);
    });
});
