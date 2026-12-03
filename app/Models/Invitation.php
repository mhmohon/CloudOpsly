<?php

namespace App\Models;

use App\Enums\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * An invitation to join a workspace, or, from the panel owner, to a workspace of the
 * person's own. The link carries a random token; only its hash is stored, so a leaked
 * database does not hand out working links.
 *
 * @property int $id
 * @property string $email
 * @property UserRole $role
 * @property bool $new_workspace
 * @property string $token_hash
 * @property int|null $invited_by
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $created_at
 * @property-read User|null $inviter null once the person who invited was removed
 */
class Invitation extends Model
{
    use Concerns\BelongsToWorkspace;

    public const VALID_DAYS = 7;

    protected $fillable = ['workspace_id', 'email', 'role', 'new_workspace', 'token_hash', 'invited_by', 'expires_at'];

    protected function casts(): array
    {
        return [
            'role' => UserRole::class,
            'new_workspace' => 'boolean',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * Invite someone, or renew their pending invitation with a new link.
     *
     * @return array{0: self, 1: string} the invitation and its one-time token
     */
    public static function issue(string $email, UserRole $role, ?User $by, bool $newWorkspace = false): array
    {
        $token = Str::random(48);

        $invitation = self::query()->updateOrCreate(['email' => Str::lower($email)], [
            // Someone getting a workspace of their own owns it.
            'role' => $newWorkspace ? UserRole::Owner : $role,
            'new_workspace' => $newWorkspace,
            'token_hash' => self::hash($token),
            'invited_by' => $by?->id,
            'expires_at' => now()->addDays(self::VALID_DAYS),
        ]);

        return [$invitation, $token];
    }

    public static function findByToken(string $token): ?self
    {
        return self::query()->withoutGlobalScope('workspace')->where('token_hash', self::hash($token))->first();
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * The link to send. It uses the panel's Public URL when there is one, since the
     * person inviting may be on localhost, which the invited person cannot open.
     */
    public static function url(string $token): string
    {
        $path = route('invitations.show', $token, absolute: false);
        $public = Setting::get(Setting::PUBLIC_URL);

        return is_string($public) && $public !== '' ? rtrim($public, '/').$path : url($path);
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    /** @return BelongsTo<User, $this> */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }
}
