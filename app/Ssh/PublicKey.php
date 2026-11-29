<?php

namespace App\Ssh;

use InvalidArgumentException;
use phpseclib3\Crypt\PublicKeyLoader;
use Throwable;

/**
 * A public key as one authorized_keys line: "type base64 [comment]".
 *
 * Only plain keys are accepted. Options such as command="..." or from="..."
 * are refused, so a pasted line cannot change what a login is allowed to do.
 */
final readonly class PublicKey
{
    public const TYPES = [
        'ssh-ed25519',
        'ssh-rsa',
        'ecdsa-sha2-nistp256',
        'ecdsa-sha2-nistp384',
        'ecdsa-sha2-nistp521',
        'sk-ssh-ed25519@openssh.com',
        'sk-ecdsa-sha2-nistp256@openssh.com',
    ];

    private function __construct(
        public string $type,
        public string $blob,
        public string $comment,
    ) {}

    /**
     * @throws InvalidArgumentException with a message the user can act on
     */
    public static function parse(string $input): self
    {
        $input = trim(str_replace("\r", '', $input));

        if (str_contains($input, 'PRIVATE KEY')) {
            throw new InvalidArgumentException('That is a private key. Paste the public key instead: the contents of the .pub file, such as ~/.ssh/id_ed25519.pub. Keep the private key to yourself.');
        }

        if (str_contains($input, "\n")) {
            throw new InvalidArgumentException('Paste one key, on a single line.');
        }

        $parts = preg_split('/\s+/', $input, 3) ?: [];
        [$type, $data] = [$parts[0] ?? '', $parts[1] ?? ''];
        $comment = trim((string) preg_replace('/[^\x20-\x7E]/', '', $parts[2] ?? ''));

        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('This doesn\'t look like a public key. It should start with ssh-ed25519, ssh-rsa or ecdsa-sha2-..., such as the contents of ~/.ssh/id_ed25519.pub.');
        }

        $blob = preg_match('/^[A-Za-z0-9+\/]+={0,2}$/', $data) ? base64_decode($data, true) : false;

        // The key data starts with its own type name, which must match the one in front.
        if ($blob === false || self::embeddedType($blob) !== $type || ! self::readable($type, $data)) {
            throw new InvalidArgumentException('The key looks cut off or changed. Copy the whole line from the .pub file again.');
        }

        if ($type === 'ssh-rsa' && strlen($blob) < 270) {
            throw new InvalidArgumentException('RSA keys shorter than 2048 bits are not safe. Create a new key with: ssh-keygen -t ed25519');
        }

        return new self($type, $blob, substr($comment, 0, 200));
    }

    /** The type name the key data starts with, as a length-prefixed string. */
    private static function embeddedType(string $blob): ?string
    {
        $length = strlen($blob) >= 4 ? unpack('N', $blob) : false;

        return $length === false ? null : substr($blob, 4, $length[1]);
    }

    /**
     * Whether the key data is a whole key. Security-key (sk-) types are not
     * understood by phpseclib, so for those only the length is checked.
     */
    private static function readable(string $type, string $data): bool
    {
        if (str_starts_with($type, 'sk-')) {
            return strlen($data) >= 80;
        }

        try {
            PublicKeyLoader::loadPublicKey($type.' '.$data);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** The line written to authorized_keys. */
    public function line(): string
    {
        return trim($this->type.' '.base64_encode($this->blob).' '.$this->comment);
    }

    /** The SHA-256 fingerprint, as `ssh-keygen -lf` prints it. */
    public function fingerprint(): string
    {
        return 'SHA256:'.rtrim(base64_encode(hash('sha256', $this->blob, true)), '=');
    }
}
