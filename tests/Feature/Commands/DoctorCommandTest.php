<?php

declare(strict_types=1);

use App\Contracts\Network;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

describe('when every check passes', function (): void {
    beforeEach(function (): void {
        doctorPassingMachine();
        routerServing([statusRoute('myapp', ['myapp.test'], 'myapp-app-1:80')]);
    });

    it('confirms Docker is running', function (): void {
        artisan('doctor')->expectsOutputToContain('✓ Docker is running');
    });

    it('confirms the project config is valid', function (): void {
        artisan('doctor')->expectsOutputToContain('✓ Project config is valid');
    });

    it('confirms the .env carries every interpolated key', function (): void {
        artisan('doctor')->expectsOutputToContain('✓ .env carries everything compose interpolates');
    });

    it('confirms the app container is on the router network', function (): void {
        artisan('doctor')->expectsOutputToContain('✓ App container is on the router network');
    });

    it('lists the URLs the checkout serves', function (): void {
        artisan('doctor')->expectsOutputToContain('· myapp serves https://myapp.test');
    });

    it('confirms the router is running', function (): void {
        artisan('doctor')->expectsOutputToContain('✓ rift-router is running');
    });

    it('confirms the admin API is only reachable from this machine', function (): void {
        artisan('doctor')->expectsOutputToContain('✓ Router admin API is only reachable from this machine');
    });

    it('confirms the admin API rejects requests from websites', function (): void {
        artisan('doctor')->expectsOutputToContain('✓ Router admin API rejects requests from websites');
    });

    it('confirms the admin API is answering', function (): void {
        artisan('doctor')->expectsOutputToContain('✓ Router admin API is answering');
    });

    it('confirms the CA certificate is trusted', function (): void {
        artisan('doctor')->expectsOutputToContain('✓ CA certificate is trusted');
    });

    it('confirms no other router runs the router image', function (): void {
        artisan('doctor')->expectsOutputToContain('✓ No other routers running the router image');
    });

    it('says everything checks out', function (): void {
        artisan('doctor')->expectsOutputToContain('everything checks out');
    });

    it('exits with success', function (): void {
        artisan('doctor')->assertExitCode(0);
    });
});

describe('on macOS when a Caddy root rift does not account for is trusted', function (): void {
    beforeEach(function (): void {
        doctorPassingMachine([
            '*find-certificate*Caddy Local Authority*' => "SHA-256 hash: ABCDEF\nSHA-256 hash: 012345\n",
            '*find-certificate*' => "SHA-256 hash: ABCDEF\n",
        ]);
        routerWithScratchTrustStore('Darwin');
        routerServing([statusRoute('myapp', ['myapp.test'], 'myapp-app-1:80')]);
    });

    it('warns about the root', function (): void {
        artisan('doctor')->expectsOutputToContain('! 1 other Caddy root is trusted in the System keychain');
    });

    it('explains how to find and delete it', function (): void {
        artisan('doctor')->expectsOutputToContain(
            'Rift only removes the roots it trusted for a router, once it trusts a newer one.',
        );
    });

    // Another tool may still use the root, so it is no problem doctor can fix.
    it('still finds everything checks out', function (): void {
        artisan('doctor')->expectsOutputToContain('everything checks out');
    });

    it('exits with success', function (): void {
        artisan('doctor')->assertExitCode(0);
    });
});

describe('on macOS when several Caddy roots rift does not account for are trusted', function (): void {
    beforeEach(function (): void {
        doctorPassingMachine([
            '*find-certificate*Caddy Local Authority*' => "SHA-256 hash: ABCDEF\nSHA-256 hash: 012345\nSHA-256 hash: 678901\n",
            '*find-certificate*' => "SHA-256 hash: ABCDEF\n",
        ]);
        routerWithScratchTrustStore('Darwin');
        routerServing([statusRoute('myapp', ['myapp.test'], 'myapp-app-1:80')]);
    });

    it('counts each of them', function (): void {
        artisan('doctor')->expectsOutputToContain('! 2 other Caddy roots are trusted in the System keychain');
    });
});

describe('on macOS when every trusted Caddy root is accounted for', function (): void {
    beforeEach(function (): void {
        doctorPassingMachine(['*find-certificate*' => "SHA-256 hash: ABCDEF\n"]);
        routerWithScratchTrustStore('Darwin');
        routerServing([statusRoute('myapp', ['myapp.test'], 'myapp-app-1:80')]);
    });

    it('does not warn about Caddy roots', function (): void {
        artisan('doctor')->doesntExpectOutputToContain('Caddy root');
    });
});

describe('when Docker is not running', function (): void {
    beforeEach(function (): void {
        doctorPassingMachine(['*docker*info*' => Process::result(exitCode: 1)]);
    });

    it('reports Docker as not running', function (): void {
        artisan('doctor')->expectsOutputToContain('✗ Docker is running');
    });

    it('explains how to start Docker', function (): void {
        artisan('doctor')
            ->expectsOutputToContain('Start Docker Desktop, OrbStack or Colima, then try again.');
    });

    it('skips the project and router checks', function (): void {
        artisan('doctor')->doesntExpectOutputToContain('PROJECT');
    });

    it('counts a single problem', function (): void {
        artisan('doctor')->expectsOutputToContain('1 problem found');
    });

    it('exits with failure', function (): void {
        artisan('doctor')->assertExitCode(1);
    });
});

describe('when run outside a git checkout', function (): void {
    beforeEach(function (): void {
        doctorPassingMachine(['*rev-parse*--show-toplevel*' => Process::result(exitCode: 128)]);
        routerServing([]);
    });

    it('skips the project checks', function (): void {
        artisan('doctor')
            ->expectsOutputToContain('· Not inside a git checkout — skipping project checks');
    });

    it('still checks the router', function (): void {
        artisan('doctor')->expectsOutputToContain('✓ rift-router is running');
    });
});

describe('when the checkout has no rift.yaml', function (): void {
    beforeEach(function (): void {
        unlink(doctorPassingMachine() . '/rift.yaml');
        routerServing([]);
    });

    it('skips the project checks', function (): void {
        artisan('doctor')->expectsOutputToContain('· No rift.yaml here — skipping project checks');
    });

    it('does not count a missing rift.yaml as a problem', function (): void {
        artisan('doctor')->assertExitCode(0);
    });
});

describe('when rift.yaml is invalid', function (): void {
    beforeEach(function (): void {
        file_put_contents(doctorPassingMachine() . '/rift.yaml', "just a string\n");
        routerServing([]);
    });

    it('reports the project config as invalid', function (): void {
        artisan('doctor')->expectsOutputToContain('✗ Project config is valid');
    });

    it('shows why the project config is invalid', function (): void {
        artisan('doctor')->expectsOutputToContain('rift.yaml must contain a YAML mapping.');
    });

    it('skips the .env check', function (): void {
        artisan('doctor')->doesntExpectOutputToContain('.env carries everything');
    });
});

describe('when the .env is missing keys', function (): void {
    beforeEach(function (): void {
        unlink(doctorPassingMachine() . '/.env');
        routerServing([]);
    });

    it('reports the .env as incomplete', function (): void {
        artisan('doctor')->expectsOutputToContain('✗ .env carries everything compose interpolates');
    });

    it('lists the missing keys and how to add them', function (): void {
        artisan('doctor')->expectsOutputToContain(
            'Missing: COMPOSE_PROJECT_NAME, GIT_COMMON_DIR, BASE_NAME, BASE_DOMAIN, ROUTER_NAME, APP_SERVICE, CONTAINER_PORT. Run `rift setup`.',
        );
    });
});

describe('when the app container is not running', function (): void {
    beforeEach(function (): void {
        doctorPassingMachine(['*docker*ps*' => "rift-router\n"]);
        routerServing([]);
    });

    it('skips the network check', function (): void {
        artisan('doctor')
            ->expectsOutputToContain('· myapp-app-1 is not running — cannot check its network');
    });

    it('does not count a stopped app container as a problem', function (): void {
        artisan('doctor')->assertExitCode(0);
    });
});

describe('when the app container is off the router network', function (): void {
    beforeEach(function (): void {
        doctorPassingMachine(['*network*inspect*' => "rift-router\n"]);
        routerServing([]);
    });

    it('reports the app container as off the router network', function (): void {
        artisan('doctor')->expectsOutputToContain('✗ App container is on the router network');
    });

    it('explains how to join the router network', function (): void {
        artisan('doctor')->expectsOutputToContain(
            'Add `networks: [default, router]` to app and an external `router` network named "${ROUTER_NAME}" to your compose file.',
        );
    });

    it('exits with failure', function (): void {
        artisan('doctor')->assertExitCode(1);
    });
});

describe('when the router is not running', function (): void {
    it('reports the router as not running', function (): void {
        doctorPassingMachine(['*docker*ps*' => '']);

        artisan('doctor')->expectsOutputToContain('✗ rift-router is running');
    });

    it('suggests starting the router when nothing holds its ports', function (): void {
        doctorPassingMachine(['*docker*ps*' => '']);

        artisan('doctor')->expectsOutputToContain('Run `rift router:start`.');
    });

    it('names the container holding ports 80 and 443', function (): void {
        doctorPassingMachine([
            "*docker*'ps'*Ports*" => "traefik\t0.0.0.0:80->80/tcp\n",
            '*docker*ps*' => '',
        ]);

        artisan('doctor')->expectsOutputToContain(
            'traefik is holding ports 80 and 443. Stop it, then run `rift router:start`.',
        );
    });

    it('names a host process holding ports 80 and 443', function (): void {
        doctorPassingMachine(['*lsof*' => "p123\ncnginx\n", '*docker*ps*' => '']);

        artisan('doctor')->expectsOutputToContain(
            'nginx is holding ports 80 and 443. Stop it, then run `rift router:start`.',
        );
    });

    it('skips the admin API check', function (): void {
        doctorPassingMachine(['*docker*ps*' => '']);

        artisan('doctor')->doesntExpectOutputToContain('Router admin API is answering');
    });
});

describe('when the running router was started with other ports', function (): void {
    beforeEach(function (): void {
        doctorPassingMachine(['*Labels*dev.rift.binding*' => "127.0.0.2:80:443\n"]);
        routerServing([statusRoute('myapp', ['myapp.test'], 'myapp-app-1:80')]);
    });

    it('asks to restart the router', function (): void {
        artisan('doctor')->expectsOutputToContain('It was started with other ports or another address. Run `rift router:restart`.');
    });

    it('keeps the router network check passing', function (): void {
        artisan('doctor')->doesntExpectOutputToContain('Add `networks: [default, router]`');
    });

    it('exits with failure', function (): void {
        artisan('doctor')->assertExitCode(1);
    });
});

describe('when the router publishes its admin API beyond this machine', function (): void {
    beforeEach(function (): void {
        doctorPassingMachine(['*PortBindings*' => adminOnEveryAddress()]);
        routerServing([statusRoute('myapp', ['myapp.test'], 'myapp-app-1:80')]);
    });

    it('reports the admin API as reachable from elsewhere', function (): void {
        artisan('doctor')->expectsOutputToContain('✗ Router admin API is only reachable from this machine');
    });

    it('names the addresses and how to recreate the router', function (): void {
        artisan('doctor')->expectsOutputToContain(
            'It is published on 0.0.0.0, so anyone on your network can rewrite the router\'s config and reach its'
            . ' certificate authority. Run `rift router:restart` to recreate it on 127.0.0.1.',
        );
    });

    it('exits with failure', function (): void {
        artisan('doctor')->assertExitCode(1);
    });
});

describe('when the router was started without the current admin settings', function (): void {
    beforeEach(function (): void {
        doctorPassingMachine(['*Labels*dev.rift.admin*' => '']);
        caddyBeforeOriginCheck([
            '/config/apps/http/servers/main/routes' => [statusRoute('myapp', ['myapp.test'], 'myapp-app-1:80')],
        ]);
    });

    it('reports that websites could reach the admin API', function (): void {
        artisan('doctor')->expectsOutputToContain('✗ Router admin API rejects requests from websites');
    });

    it('suggests restarting the router', function (): void {
        artisan('doctor')->expectsOutputToContain(
            'It was started without rift\'s current admin settings, so a website could read the router\'s config.'
            . ' Run `rift router:restart`.',
        );
    });

    it('still reads the routes from the admin API', function (): void {
        artisan('doctor')->expectsOutputToContain('· 1 route registered');
    });

    it('exits with failure', function (): void {
        artisan('doctor')->assertExitCode(1);
    });
});

describe('when the admin API is not answering', function (): void {
    beforeEach(function (): void {
        doctorPassingMachine();
        caddy([]);
    });

    it('reports the admin API as not answering', function (): void {
        artisan('doctor')->expectsOutputToContain('✗ Router admin API is answering');
    });

    it('suggests restarting the router', function (): void {
        artisan('doctor')
            ->expectsOutputToContain('The container is up but :2019 is not answering. Try `rift router:restart`.');
    });

    it('skips the CA check', function (): void {
        artisan('doctor')->doesntExpectOutputToContain('CA certificate is trusted');
    });
});

describe('when the admin API is answering', function (): void {
    it('counts the registered routes', function (array $routes, string $count): void {
        doctorPassingMachine();
        routerServing($routes);

        artisan('doctor')->expectsOutputToContain("· {$count} registered");
    })->with([
        'no route' => [[], '0 routes'],
        'one route' => [[statusRoute('myapp', ['myapp.test'])], '1 route'],
        'two routes' => [[statusRoute('myapp', ['myapp.test']), statusRoute('shop', ['shop.test'])], '2 routes'],
    ]);
});

describe('when the CA cannot be read', function (): void {
    beforeEach(function (): void {
        doctorPassingMachine(['*docker*cp*' => Process::result(exitCode: 1)]);
        routerServing([]);
    });

    it('reports the CA as not trusted', function (): void {
        artisan('doctor')->expectsOutputToContain('✗ CA certificate is trusted');
    });

    it('suggests restarting the router', function (): void {
        artisan('doctor')->expectsOutputToContain('Could not read the CA. Try `rift router:restart`.');
    });
});

describe('when the CA is not trusted', function (): void {
    beforeEach(function (): void {
        doctorPassingMachine();
        routerWithScratchTrustStore();
        routerServing([]);
    });

    it('reports the CA as not trusted', function (): void {
        artisan('doctor')->expectsOutputToContain('✗ CA certificate is trusted');
    });

    it('suggests trusting the CA', function (): void {
        artisan('doctor')->expectsOutputToContain('Run `rift trust`.');
    });
});

describe('when another router runs the router image', function (): void {
    beforeEach(function (): void {
        doctorPassingMachine(['*ancestor*' => "rift-router\nold-router\n"]);
        routerServing([]);
        answerPrompts();
    });

    it('reports the competing routers', function (): void {
        artisan('doctor')
            ->expectsConfirmation('Remove them?')
            ->expectsOutputToContain('✗ No other routers running the router image');
    });

    it('names the competing routers', function (): void {
        artisan('doctor')
            ->expectsConfirmation('Remove them?')
            ->expectsOutputToContain('Found: old-router. They will compete with the shared router for ports 80 and 443.');
    });

    it('leaves the competing routers when the user declines', function (): void {
        artisan('doctor')->expectsConfirmation('Remove them?')->run();

        Process::assertNotRan(fn (PendingProcess $process): bool => $process->command === ['docker', 'rm', '-f', 'old-router']);
    });

    it('removes every competing router when the user agrees', function (): void {
        artisan('doctor')->expectsConfirmation('Remove them?', 'yes')->run();

        Process::assertRan(fn (PendingProcess $process): bool => $process->command === ['docker', 'rm', '-f', 'old-router']);
    });

    it('says which competing router it removed', function (): void {
        artisan('doctor')
            ->expectsConfirmation('Remove them?', 'yes')
            ->expectsOutputToContain('removed old-router');
    });
});

describe('when a competing router cannot be removed', function (): void {
    beforeEach(function (): void {
        doctorPassingMachine([
            '*ancestor*' => "rift-router\nold-router\n",
            '*docker*rm*' => Process::result(exitCode: 1),
        ]);
        routerServing([]);
        answerPrompts();
    });

    it('says which competing router it could not remove', function (): void {
        artisan('doctor')
            ->expectsConfirmation('Remove them?', 'yes')
            ->expectsOutputToContain('could not remove old-router');
    });
});

describe('when the project domain does not resolve', function (): void {
    beforeEach(function (): void {
        doctorPassingMachine();
        app()->instance(Network::class, fakeNetwork());
    });

    it('says the domain does not resolve and how to fix it', function (): void {
        artisan('doctor')->expectsOutputToContain(
            'It does not resolve to an IPv4 address. Point myapp.test and its subdomains at 127.0.0.1',
        );
    });

    it('exits with failure', function (): void {
        artisan('doctor')->assertExitCode(1);
    });
});

describe('when the project domain resolves elsewhere', function (): void {
    beforeEach(function (): void {
        doctorPassingMachine();
        app()->instance(Network::class, fakeNetwork(['myapp.test' => ['10.0.0.8', '10.0.0.9']], ['127.0.0.1']));
    });

    it('names every address the domain resolves to', function (): void {
        artisan('doctor')->expectsOutputToContain('It resolves to 10.0.0.8, 10.0.0.9, which this machine does not hold.');
    });

    it('exits with failure', function (): void {
        artisan('doctor')->assertExitCode(1);
    });
});

describe('when the project domain resolves to an address this machine holds', function (): void {
    beforeEach(function (): void {
        doctorPassingMachine();
        routerServing([statusRoute('myapp', ['myapp.test'], 'myapp-app-1:80')]);
    });

    it('passes the DNS check, as the router listens on every address', function (string ...$addresses): void {
        app()->instance(Network::class, fakeNetwork(['myapp.test' => array_values($addresses)], ['127.0.0.1', '127.0.0.53', '192.168.1.5']));

        artisan('doctor')->expectsOutputToContain('myapp.test resolves to this machine')->assertExitCode(0);
    })->with([
        'another loopback address' => ['127.0.0.53'],
        'a network address' => ['192.168.1.5'],
        'one of several addresses' => ['10.0.0.8', '127.0.0.1'],
    ]);
});

describe('when the project domain resolves to a loopback address this machine does not hold', function (): void {
    beforeEach(function (): void {
        doctorPassingMachine();
        routerServing([statusRoute('myapp', ['myapp.test'], 'myapp-app-1:80')]);
        // As on macOS after a reboot drops the alias dnsmasq still answers with.
        app()->instance(Network::class, fakeNetwork(['myapp.test' => ['127.0.0.2']], ['127.0.0.1']));
    });

    it('says the address is not held and how to fix it', function (): void {
        artisan('doctor')->expectsOutputToContain(
            'It resolves to 127.0.0.2, which this machine does not hold. Point myapp.test and its subdomains at 127.0.0.1',
        );
    });

    it('exits with failure', function (): void {
        artisan('doctor')->assertExitCode(1);
    });
});

describe('when the router binds an address of its own', function (): void {
    beforeEach(function (): void {
        // The running router was started with the bind address.
        doctorPassingMachine(['*Labels*dev.rift.binding*' => "127.0.0.2:80:443\n"], routerConfig: "router:\n  bind: 127.0.0.2\n");
        routerServing([statusRoute('myapp', ['myapp.test'], 'myapp-app-1:80')]);
    });

    it('passes when the domain resolves to the bind address and the address is assigned', function (string ...$addresses): void {
        app()->instance(Network::class, fakeNetwork(['myapp.test' => array_values($addresses)], ['127.0.0.2']));

        artisan('doctor')->assertExitCode(0);
    })->with([
        'only the bind address' => ['127.0.0.2'],
        'the bind address among others' => ['127.0.0.1', '127.0.0.2'],
    ]);

    it('fails the DNS check when the domain resolves to the default loopback address', function (): void {
        app()->instance(Network::class, fakeNetwork(['myapp.test' => ['127.0.0.1']], ['127.0.0.2']));

        artisan('doctor')
            ->expectsOutputToContain('It resolves to 127.0.0.1. Point myapp.test and its subdomains at 127.0.0.2')
            ->assertExitCode(1);
    });

    it('shows how to assign a missing bind address', function (): void {
        app()->instance(Network::class, fakeNetwork(['myapp.test' => ['127.0.0.2']]));

        artisan('doctor')
            ->expectsOutputToContain('127.0.0.2 is assigned to this machine')
            ->expectsOutputToContain('Assign 127.0.0.2.')
            ->assertExitCode(1);
    });
});

describe('when several checks fail', function (): void {
    beforeEach(function (): void {
        doctorPassingMachine(['*network*inspect*' => "rift-router\n", '*docker*cp*' => Process::result(exitCode: 1)]);
        routerServing([]);
    });

    it('counts every problem in the summary', function (): void {
        artisan('doctor')->expectsOutputToContain('2 problems found');
    });
});
