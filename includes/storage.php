<?php
declare(strict_types=1);

function s3_request(array $config, string $method, string $key, string $body = '', string $contentType = 'application/octet-stream'): bool
{
    $endpoint = rtrim((string)($config['s3_endpoint'] ?? ''), '/');
    $bucket = (string)($config['s3_bucket'] ?? '');
    $region = (string)($config['s3_region'] ?? 'us-east-1');
    $accessKey = (string)($config['s3_key'] ?? '');
    $secretKey = (string)($config['s3_secret'] ?? '');

    if ($endpoint === '' || $bucket === '' || $accessKey === '' || $secretKey === '') {
        return false;
    }

    $key = ltrim($key, '/');
    $url = "{$endpoint}/{$bucket}/{$key}";
    $parts = parse_url($url);
    $host = ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
    $uri = $parts['path'] ?? '/';

    $amzDate = gmdate('Ymd\THis\Z');
    $dateStamp = gmdate('Ymd');
    $payloadHash = hash('sha256', $body);

    $canonicalHeaders = "host:{$host}\nx-amz-content-sha256:{$payloadHash}\nx-amz-date:{$amzDate}\n";
    $signedHeaders = 'host;x-amz-content-sha256;x-amz-date';
    $canonicalRequest = "{$method}\n{$uri}\n\n{$canonicalHeaders}\n{$signedHeaders}\n{$payloadHash}";

    $scope = "{$dateStamp}/{$region}/s3/aws4_request";
    $stringToSign = "AWS4-HMAC-SHA256\n{$amzDate}\n{$scope}\n" . hash('sha256', $canonicalRequest);

    $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $secretKey, true);
    $kRegion = hash_hmac('sha256', $region, $kDate, true);
    $kService = hash_hmac('sha256', 's3', $kRegion, true);
    $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
    $signature = hash_hmac('sha256', $stringToSign, $kSigning);

    $auth = "AWS4-HMAC-SHA256 Credential={$accessKey}/{$scope}, SignedHeaders={$signedHeaders}, Signature={$signature}";

    $headers = [
        "Host: {$host}",
        "x-amz-date: {$amzDate}",
        "x-amz-content-sha256: {$payloadHash}",
        "Authorization: {$auth}",
        "Content-Type: {$contentType}",
    ];

    $ctx = stream_context_create([
        'http' => [
            'method'        => $method,
            'header'        => implode("\r\n", $headers),
            'content'       => $body,
            'timeout'       => 15,
            'ignore_errors' => true,
            'follow_location' => 0,
            'max_redirects' => 0,
        ],
    ]);
    @file_get_contents($url, false, $ctx);
    $statusLine = $http_response_header[0] ?? '';
    return (bool)preg_match('/\s20[04]\s/', $statusLine);
}

function storage_put_file(string $relPath, string $localFilePath, string $mime = 'application/octet-stream'): bool
{
    global $config;
    if (($config['storage_driver'] ?? 'local') !== 's3') {
        return true;
    }
    $bytes = @file_get_contents($localFilePath);
    if ($bytes === false) {
        return false;
    }
    $ok = s3_request($config, 'PUT', $relPath, $bytes, $mime);
    if ($ok) {
        @unlink($localFilePath);
    }
    return $ok;
}

function storage_delete_file(string $relPath): void
{
    global $config;
    if (($config['storage_driver'] ?? 'local') === 's3') {
        s3_request($config, 'DELETE', $relPath);
        return;
    }
    $clean = ltrim(str_replace('\\', '/', $relPath), '/');
    if (str_starts_with($clean, 'uploads/')) {
        $full = __DIR__ . '/../' . $clean;
        if (is_file($full)) {
            @unlink($full);
        }
    }
}

/**
 * Единая точка генерации URL медиафайлов:
 * - Приватные вложения чата и голосовые ВСЕГДА отдаются через media.php (контроль доступа + X-Accel-Redirect).
 * - При использовании S3 публичные медиа ведут на s3_public_url.
 */
function media_url(string $relPath): string
{
    global $config;
    $clean = ltrim(str_replace('\\', '/', $relPath), '/');
    if (str_starts_with($clean, 'uploads/chat/') || str_starts_with($clean, 'uploads/voice/')) {
        return base_url('media.php?path=' . rawurlencode($clean));
    }
    if (($config['storage_driver'] ?? 'local') === 's3' && !empty($config['s3_public_url'])) {
        return rtrim((string)$config['s3_public_url'], '/') . '/' . $clean;
    }
    return base_url($clean);
}
