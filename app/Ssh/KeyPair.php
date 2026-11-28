<?php

namespace App\Ssh;

use phpseclib3\Crypt\EC;
use phpseclib3\Crypt\PublicKeyLoader;

/**
 * An Ed25519 key pair in OpenSSH format.
 */
final readonly class KeyPair
{
    public function __construct(
        public string $privateKey,
        public string $publicKey,
    ) {}

    public static function generate(string $comment): self
    {
        $key = EC::createKey('Ed25519');

        return new self(
            privateKey: $key->toString('OpenSSH'),
            publicKey: $key->getPublicKey()->toString('OpenSSH', ['comment' => $comment]),
        );
    }

    /**
     * The SHA-256 fingerprint of a public key, as `ssh-keygen -lf` prints it.
     */
    public static function fingerprint(string $publicKey): string
    {
        return 'SHA256:'.PublicKeyLoader::loadPublicKey($publicKey)->getFingerprint('sha256');
    }
}
