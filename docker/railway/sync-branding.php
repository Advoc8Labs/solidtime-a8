<?php

declare(strict_types=1);

// Railway buckets are private. Publish only these bundled branding assets to
// public-files; identical public copies are served by the app at /public-files/branding/.
require __DIR__.'/../../vendor/autoload.php';

use Aws\S3\S3Client;

if (! getenv('PUBLIC_ASSETS_BUCKET')) {
    fwrite(STDOUT, "[branding] public-files bucket not configured; using bundled assets\n");
    exit(0);
}

try {
    $client = new S3Client([
        'version' => 'latest',
        'region' => getenv('PUBLIC_ASSETS_REGION') ?: 'auto',
        'endpoint' => getenv('PUBLIC_ASSETS_ENDPOINT'),
        'credentials' => [
            'key' => getenv('PUBLIC_ASSETS_ACCESS_KEY_ID'),
            'secret' => getenv('PUBLIC_ASSETS_SECRET_ACCESS_KEY'),
        ],
        'use_path_style_endpoint' => false,
        'retries' => 2,
        'http' => ['connect_timeout' => 5, 'timeout' => 20],
    ]);
    $bucket = getenv('PUBLIC_ASSETS_BUCKET');
    $types = ['png' => 'image/png', 'ico' => 'image/x-icon', 'webmanifest' => 'application/manifest+json', 'xml' => 'application/xml'];
    $files = glob(__DIR__.'/../../public/public-files/branding/*');
    $count = 0;
    foreach ($files as $file) {
        $extension = pathinfo($file, PATHINFO_EXTENSION);
        if (! isset($types[$extension])) {
            continue;
        }
        $key = 'branding/'.basename($file);
        $body = file_get_contents($file);
        $sha = hash('sha256', $body);
        $client->putObject([
            'Bucket' => $bucket,
            'Key' => $key,
            'Body' => $body,
            'ContentType' => $types[$extension],
            'CacheControl' => 'public, max-age=3600',
            'Metadata' => ['sha256' => $sha],
        ]);
        $stored = $client->getObject(['Bucket' => $bucket, 'Key' => $key]);
        if (! hash_equals($sha, hash('sha256', (string) $stored['Body']))) {
            throw new RuntimeException('Asset read-back verification failed');
        }
        $count++;
    }
    fwrite(STDOUT, "[branding] uploaded and verified {$count} assets in public-files\n");
} catch (Throwable $exception) {
    // SDK exception messages may contain signed URLs; never log them.
    fwrite(STDERR, "[branding] bucket sync failed (".get_class($exception)."); bundled public assets remain available\n");
    exit(1);
}
