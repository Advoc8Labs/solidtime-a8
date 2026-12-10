<?php

declare(strict_types=1);

/*
 * Liveness endpoint for the worker and scheduler roles.
 *
 * Those containers serve no HTTP, so without this Railway reports SUCCESS for a
 * crash-looped queue worker forever. The check is a real dependency probe: the
 * role's own process has to be running *and* the database has to answer.
 */

function processRunning(string $pattern): bool
{
    exec('pgrep -f '.escapeshellarg($pattern).' >/dev/null 2>&1', $ignored, $code);

    return $code === 0;
}

function databaseUp(): bool
{
    $host = getenv('DB_HOST') ?: '127.0.0.1';
    $port = getenv('DB_PORT') ?: '5432';
    $name = getenv('DB_DATABASE') ?: 'railway';
    try {
        $pdo = new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=prefer', $host, $port, $name),
            (string) (getenv('DB_USERNAME') ?: 'postgres'),
            (string) (getenv('DB_PASSWORD') ?: ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
        );

        return (bool) $pdo->query('SELECT 1')->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

$mode = getenv('CONTAINER_MODE') ?: 'worker';
$pattern = $mode === 'scheduler' ? 'supercronic' : 'artisan queue:work';

$process = processRunning($pattern);
$database = databaseUp();
$healthy = $process && $database;

http_response_code($healthy ? 200 : 503);
header('Content-Type: application/json');
echo json_encode([
    'healthy' => $healthy,
    'mode' => $mode,
    'process' => $process,
    'database' => $database,
], JSON_THROW_ON_ERROR);
