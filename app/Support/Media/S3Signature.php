<?php

namespace App\Support\Media;

use DateTimeInterface;
use DateTimeZone;

/**
 * The headers of a signed S3 request (AWS Signature Version 4), which
 * Cloudflare R2 speaks too. Only what the Gallery needs - PUT and DELETE of
 * one object, body in memory - so no AWS package has to be uploaded to an
 * FTP-only host.
 */
final class S3Signature
{
    /**
     * @param  array<string, string>  $headers  more headers to sign and send
     * @return array<string, string> the headers to send, Authorization included
     */
    public static function headers(
        string $method,
        string $url,
        string $body,
        string $keyId,
        string $secret,
        string $region,
        DateTimeInterface $at,
        array $headers = [],
    ): array {
        // The signature's own clock is UTC, whatever the app's is.
        $utc = \DateTimeImmutable::createFromInterface($at)->setTimezone(new DateTimeZone('UTC'));
        $stamp = $utc->format('Ymd\THis\Z');
        $day = $utc->format('Ymd');
        $hash = hash('sha256', $body);

        $send = [...$headers, 'x-amz-content-sha256' => $hash, 'x-amz-date' => $stamp];

        $signed = ['host' => (string) parse_url($url, PHP_URL_HOST)];
        foreach ($send as $name => $value) {
            $signed[strtolower($name)] = trim($value);
        }
        ksort($signed);

        $names = implode(';', array_keys($signed));
        $lines = implode('', array_map(fn ($name, $value) => "{$name}:{$value}\n", array_keys($signed), $signed));

        $request = implode("\n", [$method, (string) parse_url($url, PHP_URL_PATH), '', $lines, $names, $hash]);
        $scope = "{$day}/{$region}/s3/aws4_request";
        $toSign = implode("\n", ['AWS4-HMAC-SHA256', $stamp, $scope, hash('sha256', $request)]);

        $key = 'AWS4'.$secret;
        foreach ([$day, $region, 's3', 'aws4_request'] as $part) {
            $key = hash_hmac('sha256', $part, $key, true);
        }

        $send['Authorization'] = "AWS4-HMAC-SHA256 Credential={$keyId}/{$scope}, SignedHeaders={$names}, Signature=".hash_hmac('sha256', $toSign, $key);

        return $send;
    }
}
