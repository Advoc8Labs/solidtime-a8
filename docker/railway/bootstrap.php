<?php

declare(strict_types=1);

/*
 * Railway boot helper for solidtime.
 *
 *   keys <dir>  elect APP_KEY and the Passport RSA keypair through the shared
 *               database and write them to <dir> for the entrypoint to export
 *   wait        block until the application schema exists
 *   seed        create the first admin account and the OAuth clients
 *
 * Everything is idempotent: state lives in `railway_self_host_keys`, a table
 * this script owns and Laravel's migrator never looks at.
 */

const STATE_TABLE = 'railway_self_host_keys';

function out(string $message): void
{
    fwrite(STDOUT, '[railway] '.$message.PHP_EOL);
}

function dsn(): array
{
    $url = getenv('DATABASE_URL') ?: '';
    if ($url !== '') {
        $p = parse_url($url);
        if (is_array($p) && isset($p['host'])) {
            return [
                'host' => $p['host'],
                'port' => (string) ($p['port'] ?? 5432),
                'name' => ltrim($p['path'] ?? '/postgres', '/'),
                'user' => urldecode((string) ($p['user'] ?? 'postgres')),
                'pass' => urldecode((string) ($p['pass'] ?? '')),
            ];
        }
    }

    return [
        'host' => getenv('DB_HOST') ?: '127.0.0.1',
        'port' => getenv('DB_PORT') ?: '5432',
        'name' => getenv('DB_DATABASE') ?: 'railway',
        'user' => getenv('DB_USERNAME') ?: 'postgres',
        'pass' => getenv('DB_PASSWORD') ?: '',
    ];
}

/**
 * Railway starts every service at once, so the database is routinely not
 * listening yet on a cold deploy. Retry rather than crash-looping.
 */
function connect(int $attempts = 40, int $delay = 5): PDO
{
    $c = dsn();
    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=prefer', $c['host'], $c['port'], $c['name']);
    $last = null;
    for ($i = 1; $i <= $attempts; $i++) {
        try {
            return new PDO($dsn, $c['user'], $c['pass'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 10,
            ]);
        } catch (Throwable $e) {
            $last = $e;
            out('database not reachable yet (attempt '.$i.'), retrying in '.$delay.'s');
            sleep($delay);
        }
    }
    throw new RuntimeException('database unreachable: '.($last ? $last->getMessage() : 'unknown'));
}

function ensureStateTable(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS '.STATE_TABLE.' ('
        .'name text PRIMARY KEY, '
        .'value text NOT NULL, '
        .'created_at timestamptz NOT NULL DEFAULT now())');
}

function stateGet(PDO $pdo, string $name): ?string
{
    $s = $pdo->prepare('SELECT value FROM '.STATE_TABLE.' WHERE name = :n');
    $s->execute(['n' => $name]);
    $v = $s->fetchColumn();

    return $v === false ? null : (string) $v;
}

/** Writes only if nobody else won the race; returns the value that actually stuck. */
function stateClaim(PDO $pdo, string $name, string $value): string
{
    $s = $pdo->prepare('INSERT INTO '.STATE_TABLE.' (name, value) VALUES (:n, :v) ON CONFLICT (name) DO NOTHING');
    $s->execute(['n' => $name, 'v' => $value]);

    return stateGet($pdo, $name) ?? $value;
}

function generateAppKey(): string
{
    return 'base64:'.base64_encode(random_bytes(32));
}

/**
 * @return array{0: string, 1: string} [private PEM, public PEM]
 */
function generateKeypair(): array
{
    $key = @openssl_pkey_new([
        'private_key_bits' => 4096,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    if ($key !== false) {
        $private = '';
        if (@openssl_pkey_export($key, $private)) {
            $details = openssl_pkey_get_details($key);
            if (is_array($details) && isset($details['key'])) {
                return [$private, (string) $details['key']];
            }
        }
    }

    // Some builds ship no usable openssl.cnf for the extension; the CLI still works.
    out('falling back to the openssl binary for key generation');
    $private = shell_exec('openssl genrsa 4096 2>/dev/null');
    if (! is_string($private) || ! str_contains($private, 'PRIVATE KEY')) {
        throw new RuntimeException('unable to generate an RSA keypair');
    }
    $tmp = tempnam(sys_get_temp_dir(), 'rsa');
    file_put_contents($tmp, $private);
    $public = shell_exec('openssl rsa -in '.escapeshellarg($tmp).' -pubout 2>/dev/null');
    unlink($tmp);
    if (! is_string($public) || ! str_contains($public, 'PUBLIC KEY')) {
        throw new RuntimeException('unable to derive the RSA public key');
    }

    return [$private, $public];
}

function cmdKeys(string $dir): void
{
    $pdo = connect();
    ensureStateTable($pdo);

    $appKey = stateGet($pdo, 'app_key') ?? stateClaim($pdo, 'app_key', generateAppKey());

    $pair = stateGet($pdo, 'passport_keypair');
    if ($pair === null) {
        out('generating a 4096 bit Passport keypair, this takes a few seconds');
        [$newPrivate, $newPublic] = generateKeypair();
        // Both halves are claimed under one name so a lost race cannot pair a
        // private key from one container with a public key from another.
        $pair = stateClaim($pdo, 'passport_keypair', json_encode(
            ['private' => $newPrivate, 'public' => $newPublic],
            JSON_THROW_ON_ERROR
        ));
    }
    $decoded = json_decode($pair, true, 512, JSON_THROW_ON_ERROR);
    $private = (string) $decoded['private'];
    $public = (string) $decoded['public'];

    if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
        throw new RuntimeException('cannot create '.$dir);
    }
    file_put_contents($dir.'/app_key', $appKey);
    file_put_contents($dir.'/passport_private_key', $private);
    file_put_contents($dir.'/passport_public_key', $public);
    chmod($dir.'/passport_private_key', 0600);
    out('application keys ready');
}

function schemaReady(PDO $pdo): bool
{
    $s = $pdo->query("SELECT to_regclass('public.users') IS NOT NULL AND to_regclass('public.oauth_clients') IS NOT NULL");

    return (bool) $s->fetchColumn();
}

function cmdWait(int $attempts = 60, int $delay = 5): void
{
    $pdo = connect();
    for ($i = 1; $i <= $attempts; $i++) {
        if (schemaReady($pdo)) {
            out('schema is present');

            return;
        }
        out('waiting for the schema (attempt '.$i.')');
        sleep($delay);
    }
    throw new RuntimeException('schema never appeared');
}

function bootLaravel(): object
{
    require '/var/www/html/vendor/autoload.php';
    /** @var \Illuminate\Foundation\Application $app */
    $app = require '/var/www/html/bootstrap/app.php';
    $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

    return $app;
}

function cmdSeed(): void
{
    $pdo = connect();
    ensureStateTable($pdo);
    if (! schemaReady($pdo)) {
        out('schema missing, skipping first-run bootstrap');

        return;
    }

    bootLaravel();

    // --- first administrator ------------------------------------------------
    if (stateGet($pdo, 'bootstrap_admin') === null) {
        $email = strtolower(trim((string) (getenv('ADMIN_EMAIL') ?: '')));
        $password = (string) (getenv('ADMIN_PASSWORD') ?: '');
        $name = (string) (getenv('ADMIN_NAME') ?: 'Admin User');

        if ($email === '' || $password === '') {
            out('ADMIN_EMAIL or ADMIN_PASSWORD not set, no account created');
        } elseif (\App\Models\User::query()->where('is_placeholder', '=', false)->exists()) {
            out('users already exist, not creating the bootstrap administrator');
            stateClaim($pdo, 'bootstrap_admin', 'skipped');
        } else {
            \Illuminate\Support\Facades\DB::transaction(function () use ($name, $email, $password): void {
                app(\App\Service\UserService::class)->createUser(
                    $name,
                    $email,
                    $password,
                    'UTC',
                    \App\Enums\Weekday::Monday,
                    null,
                    verifyEmail: true
                );
            });
            out('created the first administrator '.$email);
            stateClaim($pdo, 'bootstrap_admin', $email);
        }
    }

    // --- OAuth clients ------------------------------------------------------
    // solidtime's desktop app, its browser extensions and user API tokens each
    // need a Passport client that only exists once someone runs the CLI. A
    // template deploy has nobody to run it, so create them here, once.
    $clients = [
        'oauth_client_personal' => ['--personal' => true, '--name' => 'API'],
        'oauth_client_desktop' => [
            '--name' => 'desktop',
            '--redirect_uri' => 'solidtime://oauth/callback',
            '--public' => true,
        ],
        'oauth_client_browser_extension' => [
            '--name' => 'browser-extension',
            '--redirect_uri' => 'https://3369f72567118d8c03fb34880e9d6378d3b0c569.extensions.allizom.org/,https://hpanifeankiobmgbemnhjmhpjeebdhdd.chromiumapp.org/',
            '--public' => true,
        ],
    ];
    foreach ($clients as $marker => $options) {
        if (stateGet($pdo, $marker) !== null) {
            continue;
        }
        try {
            \Illuminate\Support\Facades\Artisan::call('passport:client', $options + ['--no-interaction' => true]);
            $output = trim(\Illuminate\Support\Facades\Artisan::output());
            out('passport:client '.$marker.': '.$output);
            stateClaim($pdo, $marker, 'created');
        } catch (Throwable $e) {
            out('passport:client '.$marker.' failed: '.$e->getMessage());
        }
    }
}

$command = $argv[1] ?? '';
try {
    switch ($command) {
        case 'keys':
            cmdKeys($argv[2] ?? '/tmp/railway-keys');
            break;
        case 'wait':
            cmdWait();
            break;
        case 'seed':
            cmdSeed();
            break;
        default:
            fwrite(STDERR, "usage: bootstrap.php keys <dir>|wait|seed\n");
            exit(2);
    }
} catch (Throwable $e) {
    fwrite(STDERR, '[railway] '.$command.' failed: '.$e->getMessage().PHP_EOL);
    exit(1);
}
