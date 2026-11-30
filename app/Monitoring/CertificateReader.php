<?php

namespace App\Monitoring;

use Carbon\CarbonImmutable;

/**
 * Reads when the certificate a host serves on port 443 expires.
 */
class CertificateReader
{
    /**
     * @return CarbonImmutable|null null when no certificate could be read
     */
    public function expiresAt(string $host): ?CarbonImmutable
    {
        $context = stream_context_create(['ssl' => [
            'capture_peer_cert' => true,
            'verify_peer' => false,
            'verify_peer_name' => false,
            'SNI_enabled' => true,
            'peer_name' => $host,
        ]]);

        $client = @stream_socket_client("ssl://{$host}:443", $errno, $error, 10, STREAM_CLIENT_CONNECT, $context);

        if ($client === false) {
            return null;
        }

        $certificate = stream_context_get_params($client)['options']['ssl']['peer_certificate'] ?? null;
        fclose($client);

        $parsed = $certificate !== null ? openssl_x509_parse($certificate) : false;

        return is_array($parsed) && isset($parsed['validTo_time_t'])
            ? CarbonImmutable::createFromTimestamp($parsed['validTo_time_t'])
            : null;
    }
}
