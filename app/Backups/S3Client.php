<?php

namespace App\Backups;

use App\Models\BackupStorage;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Signs links to objects in an S3-compatible bucket (AWS Signature Version 4, in the
 * query string), and makes the few requests the panel itself needs.
 *
 * Servers never see the storage keys: each backup or restore gets links that allow
 * one action on one object and expire after a few hours.
 */
final class S3Client
{
    /** The longest a signed link may last under Signature Version 4. */
    public const MAX_EXPIRY_SECONDS = 604800;

    public function __construct(private BackupStorage $storage) {}

    /**
     * A link that allows $method on $key for $seconds, with no other headers needed.
     */
    public function presign(string $method, string $key, int $seconds, ?CarbonImmutable $now = null): string
    {
        $now = ($now ?? CarbonImmutable::now())->utc();
        $date = $now->format('Ymd');
        $time = $now->format('Ymd\THis\Z');
        $region = $this->storage->region;
        $scope = "{$date}/{$region}/s3/aws4_request";

        [$scheme, $host, $path] = $this->location($key);

        $query = [
            'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential' => $this->storage->access_key.'/'.$scope,
            'X-Amz-Date' => $time,
            'X-Amz-Expires' => (string) min(max($seconds, 1), self::MAX_EXPIRY_SECONDS),
            'X-Amz-SignedHeaders' => 'host',
        ];
        ksort($query);
        $canonicalQuery = implode('&', array_map(
            fn (string $name, string $value) => rawurlencode($name).'='.rawurlencode($value),
            array_keys($query), $query,
        ));

        $canonicalRequest = implode("\n", [
            strtoupper($method),
            $path,
            $canonicalQuery,
            "host:{$host}\n",
            'host',
            'UNSIGNED-PAYLOAD',
        ]);

        $stringToSign = implode("\n", ['AWS4-HMAC-SHA256', $time, $scope, hash('sha256', $canonicalRequest)]);

        $signingKey = hash_hmac('sha256', 'aws4_request',
            hash_hmac('sha256', 's3',
                hash_hmac('sha256', $region,
                    hash_hmac('sha256', $date, 'AWS4'.$this->storage->secret_key, true), true), true), true);

        $signature = hash_hmac('sha256', $stringToSign, $signingKey);

        return "{$scheme}://{$host}{$path}?{$canonicalQuery}&X-Amz-Signature={$signature}";
    }

    /**
     * The scheme, host (with a port that is not the default) and encoded path of an object.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function location(string $key): array
    {
        $endpoint = parse_url(rtrim($this->storage->endpoint, '/'));
        $scheme = $endpoint['scheme'] ?? 'https';
        $host = $endpoint['host'] ?? throw new RuntimeException('The storage endpoint is not a valid address.');
        $port = $endpoint['port'] ?? null;

        if ($port !== null && ! ($scheme === 'https' && $port === 443) && ! ($scheme === 'http' && $port === 80)) {
            $host .= ':'.$port;
        }

        $segments = array_map('rawurlencode', explode('/', ltrim($key, '/')));

        if ($this->storage->path_style) {
            return [$scheme, $host, '/'.rawurlencode($this->storage->bucket).'/'.implode('/', $segments)];
        }

        return [$scheme, $this->storage->bucket.'.'.$host, '/'.implode('/', $segments)];
    }

    public function put(string $key, string $contents): void
    {
        $this->check(Http::timeout(30)->withBody($contents, 'application/octet-stream')->put($this->presign('PUT', $key, 300)), 'upload');
    }

    public function get(string $key): string
    {
        $response = Http::timeout(30)->get($this->presign('GET', $key, 300));
        $this->check($response, 'download');

        return $response->body();
    }

    public function delete(string $key): void
    {
        $response = Http::timeout(30)->delete($this->presign('DELETE', $key, 300));

        // Already gone is fine.
        if ($response->status() !== 404) {
            $this->check($response, 'delete');
        }
    }

    /**
     * Write, read back and remove a small file, to prove the settings work.
     *
     * @throws RuntimeException with a message for people
     */
    public function test(): void
    {
        $key = ltrim($this->storage->prefix().'/.panel-test-'.bin2hex(random_bytes(6)), '/');
        $contents = 'Written by '.config('app.name').' to check the backup storage settings.';

        try {
            $this->put($key, $contents);

            if ($this->get($key) !== $contents) {
                throw new RuntimeException('The file read back did not match what was written.');
            }

            $this->delete($key);
        } catch (ConnectionException $e) {
            throw new RuntimeException('Could not reach the storage: '.$e->getMessage(), previous: $e);
        }
    }

    private function check(Response $response, string $action): void
    {
        if ($response->successful()) {
            return;
        }

        $code = null;
        $message = null;
        if (preg_match('#<Code>([^<]+)</Code>#', $response->body(), $match)) {
            $code = $match[1];
        }
        if (preg_match('#<Message>([^<]+)</Message>#', $response->body(), $match)) {
            $message = $match[1];
        }

        $hint = match ($code) {
            'SignatureDoesNotMatch' => ' Check the secret key and region.',
            'InvalidAccessKeyId' => ' Check the access key.',
            'NoSuchBucket' => ' Check the bucket name.',
            'AccessDenied' => ' The key needs permission to read, write and delete objects in this bucket.',
            'PermanentRedirect', 'AuthorizationHeaderMalformed' => ' Check the region and endpoint for this bucket.',
            default => '',
        };

        throw new RuntimeException(
            "The storage refused to {$action} (HTTP {$response->status()}".($code ? ", {$code}" : '').').'
            .($message ? " {$message}" : '').$hint,
        );
    }
}
