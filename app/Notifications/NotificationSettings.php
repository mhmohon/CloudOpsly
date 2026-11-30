<?php

namespace App\Notifications;

use App\Models\Setting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * Where deploy notifications go. Webhook URLs are secrets, so they are stored encrypted.
 */
final class NotificationSettings
{
    private const SLACK = 'notify_slack_url';

    private const DISCORD = 'notify_discord_url';

    private const EMAILS = 'notify_emails';

    private const ON_SUCCESS = 'notify_on_success';

    /**
     * @param  list<string>  $emails
     */
    public function __construct(
        public readonly ?string $slackUrl = null,
        public readonly ?string $discordUrl = null,
        public readonly array $emails = [],
        public readonly bool $onSuccess = false,
    ) {}

    public static function load(): self
    {
        return new self(
            slackUrl: self::secret(self::SLACK),
            discordUrl: self::secret(self::DISCORD),
            emails: self::splitEmails((string) Setting::get(self::EMAILS, '')),
            onSuccess: Setting::get(self::ON_SUCCESS) === '1',
        );
    }

    public function save(): void
    {
        Setting::put(self::SLACK, $this->slackUrl !== null ? Crypt::encryptString($this->slackUrl) : null);
        Setting::put(self::DISCORD, $this->discordUrl !== null ? Crypt::encryptString($this->discordUrl) : null);
        Setting::put(self::EMAILS, implode(', ', $this->emails));
        Setting::put(self::ON_SUCCESS, $this->onSuccess ? '1' : '0');
    }

    public function hasChannels(): bool
    {
        return $this->slackUrl !== null || $this->discordUrl !== null || $this->emails !== [];
    }

    /**
     * @return list<string>
     */
    public static function splitEmails(string $value): array
    {
        return array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,;]+/', $value) ?: []))));
    }

    private static function secret(string $key): ?string
    {
        $value = Setting::get($key);

        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return null;
        }
    }
}
