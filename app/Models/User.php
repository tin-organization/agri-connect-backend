<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Support\ListingTypes;
use App\Support\Nid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use PHPOpenSourceSaver\JWTAuth\Contracts\JWTSubject;

class User extends Authenticatable implements JWTSubject
{
    use HasFactory, Notifiable;


    protected $attributes = [
        'role' => 'user',
    ];

    protected $fillable = [
        'name',
        'email',
        'password',
        // The NID is never mass assigned: use setNid() (BE-1.2).
        // Profile fields the user edits (BE-1.1). System-set columns
        // (avatar_media_id, phone_verified_at, profile_completed_at, role, suspended_at)
        // are deliberately not mass assignable.
        'phone',
        'division',
        'district',
        'upazila',
        'address_line',
        'show_phone_on_listings',
    ];

    /**
     * Never serialised automatically. Return users through
     * UserPublicResource (others) or UserPrivateResource (self) instead.
     */
    protected $hidden = [
        'password',
        'remember_token',
        'jwt_token',
        'email',
        'phone',
        'nid_encrypted',
        'nid_hash',
        'nid_last4',
        // Old free-text location: the column is kept but no longer used (BE-1.6.6)
        'location',
        'division',
        'upazila',
        'address_line',
        // Online status shows only `online` (BE-3.6), never the time.
        'last_active_at',
        // Moderation fields (BE-5.1): not part of user payloads.
        'role',
        'suspended_at',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'phone_verified_at' => 'datetime',
        'profile_completed_at' => 'datetime',
        'password_changed_at' => 'datetime',
        'last_active_at' => 'datetime',
        'show_phone_on_listings' => 'boolean',
        'nid_encrypted' => 'encrypted',
        'role' => UserRole::class,
        'suspended_at' => 'datetime',
    ];

    // Required by JWT
    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    public function getJWTCustomClaims()
    {
        return [];
    }

    /**
     * Store an NID: encrypted value, hash and last 4 digits. Doesn't save the model.
     * There is no plain NID column (dropped in BE-1.2.6).
     */
    public function setNid(string $plain): void
    {
        $normalized = Nid::normalize($plain);

        $this->nid_encrypted = $normalized;
        $this->nid_hash = Nid::hash($normalized);
        $this->nid_last4 = Nid::last4($normalized);
    }

    public function hasNid(): bool
    {
        return $this->nid_hash !== null;
    }

    /** "•••••••••1234", or null when the user has no NID. */
    public function nidMasked(): ?string
    {
        return Nid::mask($this->nid_last4);
    }

    /**
     * Required profile fields (config profile.required_fields) that are still empty, in config order.
     *
     * @return list<string>
     */
    public function missingProfileFields(): array
    {
        return array_values(array_filter(
            config('profile.required_fields'),
            fn (string $field) => ! $this->hasProfileField($field),
        ));
    }

    public function isProfileComplete(): bool
    {
        return $this->missingProfileFields() === [];
    }

    /**
     * Decision Q8: a password reset ends every login made before it.
     * True when a token issued at $issuedAt (JWT `iat`) is older than the last password change.
     */
    public function passwordChangedSince(int $issuedAt): bool
    {
        return $this->password_changed_at !== null
            && $issuedAt < $this->password_changed_at->getTimestamp();
    }

    /** The seller's phone may be shown to buyers: they turned it on and have a number (BE-2.1.3). */
    public function phoneAvailableOnListings(): bool
    {
        return (bool) $this->show_phone_on_listings && filled($this->phone);
    }

    private function hasProfileField(string $field): bool
    {
        return match ($field) {
            'nid' => $this->hasNid(),
            default => filled($this->getAttribute($field)),
        };
    }

    /** The current avatar (a Cloudinary file in `media`). Null when the user has none. */
    public function avatar()
    {
        return $this->belongsTo(Media::class, 'avatar_media_id');
    }

    public function consultations()
    {
        return $this->hasMany(Consultation::class);
    }

    /** Conversations the user takes part in (through conversation_participants). */
    public function conversations()
    {
        return $this->belongsToMany(Conversation::class, 'conversation_participants')
            ->withPivot([
                'last_read_message_id',
                'pinned_at',
                'muted_at',
                'archived_at',
                'cleared_up_to_message_id',
                'deleted_at',
            ])
            ->withTimestamps();
    }

    /** The user's messaging key pairs, all versions (decision E1). */
    public function messagingKeys()
    {
        return $this->hasMany(UserKey::class);
    }

    /** The current messaging key pair, or null if the user hasn't turned on chat (MQ2). */
    public function currentKey()
    {
        return $this->hasOne(UserKey::class)->ofMany('version', 'max');
    }

    /** Chat is turned on: the user has a key pair (MQ2). Load `currentKey` in lists to avoid a query per user. */
    public function hasChatEnabled(): bool
    {
        return $this->currentKey !== null;
    }

    /** At least one produce or equipment listing, in any state. Used for the "turn on chat" prompt (MQ2). */
    public function hasListings(): bool
    {
        foreach (ListingTypes::MODELS as $model) {
            if ($model::query()->where('user_id', $this->id)->exists()) {
                return true;
            }
        }

        return false;
    }

    /** Active within `messaging.online_window_minutes` (decision E7). Only this boolean is ever returned. */
    public function isOnline(): bool
    {
        return $this->last_active_at !== null
            && $this->last_active_at->gte(now()->subMinutes(config('messaging.online_window_minutes')));
    }

    /** The PIN-protected backup of the private key (decision E2). */
    public function keyBackup()
    {
        return $this->hasOne(KeyBackup::class);
    }

    /** Users I blocked (BE-5.2, decision BL1). */
    public function blocks()
    {
        return $this->hasMany(UserBlock::class, 'blocker_id');
    }

    /** Users who blocked me. */
    public function blockedBy()
    {
        return $this->hasMany(UserBlock::class, 'blocked_id');
    }

    /** The users I blocked, with `pivot->created_at` = when I blocked them. */
    public function blockedUsers()
    {
        return $this->belongsToMany(User::class, 'user_blocks', 'blocker_id', 'blocked_id')
            ->withPivot('created_at');
    }

    /** Did I block $user? */
    public function hasBlocked(User|int $user): bool
    {
        $id = $user instanceof User ? $user->id : $user;

        return $this->blocks()->where('blocked_id', $id)->exists();
    }

    /** Did $user block me? */
    public function isBlockedBy(User|int $user): bool
    {
        $id = $user instanceof User ? $user->id : $user;

        return $this->blockedBy()->where('blocker_id', $id)->exists();
    }

    /** @return list<int> ids of the users I blocked */
    public function blockedUserIds(): array
    {
        return $this->blocks()->pluck('blocked_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Blocked in either direction between me and $other (BE-5.3, decision BL1). */
    public function isBlockedWith(User|int $other): bool
    {
        $id = $other instanceof User ? $other->id : $other;

        return UserBlock::query()
            ->where(fn ($query) => $query->where('blocker_id', $this->id)->where('blocked_id', $id))
            ->orWhere(fn ($query) => $query->where('blocker_id', $id)->where('blocked_id', $this->id))
            ->exists();
    }

    /**
     * This user's content and contact are available to $viewer (BE-5.3, BL1/MOD4): neither of
     * them is suspended and there is no block in either direction.
     */
    public function isContactableBy(User $viewer): bool
    {
        return ! $this->isSuspended()
            && ! $viewer->isSuspended()
            && ! $viewer->isBlockedWith($this);
    }

    /** Phone reveals of this user's listings (seller) (BE-9.1, decision AD5). */
    public function contactRevealsReceived()
    {
        return $this->hasMany(ContactReveal::class, 'seller_id');
    }

    /** Produce listings the user owns (admin user counts, BE-9.1). */
    public function produces()
    {
        return $this->hasMany(Produce::class);
    }

    /** Equipment listings the user owns (admin user counts, BE-9.1). */
    public function equipment()
    {
        return $this->hasMany(Equipment::class);
    }

    /** Blog posts the user wrote (admin user counts, BE-9.1). */
    public function blogs()
    {
        return $this->hasMany(Blog::class);
    }

    /** Reports the user filed (admin user counts, BE-9.1). */
    public function reportsFiled()
    {
        return $this->hasMany(Report::class, 'reporter_id');
    }

    /** Reports about the user (admin user counts, BE-9.1). */
    public function reportsAgainst()
    {
        return $this->hasMany(Report::class, 'reported_user_id');
    }

    /** Phone reveals this user saw as the viewer (BE-9.1, decision AD5). */
    public function contactRevealsGiven()
    {
        return $this->hasMany(ContactReveal::class, 'viewer_id');
    }

    /** Moderation access (BE-5.1, backend plan §3.10, decision MOD3). */
    public function isAdmin(): bool
    {
        return $this->role === UserRole::ADMIN;
    }

    /** Suspended accounts are refused at login and on existing tokens (BE-5.1, decision MOD4). */
    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }
}
