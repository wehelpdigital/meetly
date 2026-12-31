<?php

namespace App\Models;

use App\Services\Media\MediaStorage;
use App\Support\Plans;
use Carbon\CarbonInterface;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * A Meetly account. The plan (free | starter | pro | business) and its end
 * date are kept in step with DS AXIS; an ended paid plan reads as Free.
 * `is_admin` opens /admin (never mass-assigned: meetly:admin or an admin grants it)
 * and lifts the plan's limits for meetings of up to 10 people (hasNoLimits): an admin works
 * with Plans::unlimited() whatever plan they hold, while planKey() stays their real plan for
 * billing and DS AXIS. Bigger webinars use webinar time, as on any plan.
 *
 * Signing in: a password, or Google (google_id; an account made with Google has password_unset until the
 * person chooses one). Two-step sign-in (App\Services\Account\TwoFactor) asks for a code after either:
 * from an authenticator app (two_factor_confirmed_at) or by e-mail (two_factor_email_at), or a recovery code.
 *
 * AI features (Settings › AI, App\Services\Ai\AiConnection): ai_mode credits | own | local; ai_provider and
 * ai_key (encrypted, never shown again) for their own Claude or Gemini key. Never mass-assigned.
 *
 * Team accounts (App\Services\Teams\Teams): team_ends_at is until when the account's team accounts are paid for
 * (never mass-assigned); team() is the account's own team, memberships() the teams this person was added to.
 */
#[Fillable(['name', 'email', 'password', 'phone', 'avatar_path', 'plan', 'plan_started_at', 'plan_ends_at', 'status', 'status_reason', 'brand', 'theme', 'chat_banned_words', 'last_seen_at', 'axis_synced_at'])]
#[Hidden(['password', 'remember_token', 'google_id', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_step', 'ai_key'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'plan_started_at' => 'datetime',
            'plan_ends_at' => 'datetime',
            'team_ends_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'axis_synced_at' => 'datetime',
            'brand' => 'array',
            'chat_banned_words' => 'array',
            'is_admin' => 'boolean',
            'password_unset' => 'boolean',
            'two_factor_secret' => 'encrypted',
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_email_at' => 'datetime',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_last_step' => 'integer',
            'ai_key' => 'encrypted',
        ];
    }

    public function supportTickets(): HasMany
    {
        return $this->hasMany(SupportTicket::class);
    }

    /** The account's own team (team accounts), once it has one. */
    public function team(): HasOne
    {
        return $this->hasOne(Team::class, 'owner_id');
    }

    /** The teams this person was added to (each is someone else's account they may work in). */
    public function memberships(): HasMany
    {
        return $this->hasMany(TeamMember::class);
    }

    /** May open /admin (a suspended admin may not). */
    public function isAdmin(): bool
    {
        return (bool) $this->is_admin && ! $this->isSuspended();
    }

    public function rooms(): HasMany
    {
        return $this->hasMany(MeetRoom::class, 'usersId');
    }

    public function recordings(): HasMany
    {
        return $this->hasMany(MeetRecording::class, 'usersId');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function hourCredits(): HasMany
    {
        return $this->hasMany(HourCredit::class);
    }

    /** The plan key in effect now (a paid plan past its end date is Free). */
    public function planKey(): string
    {
        $key = (string) ($this->plan ?: 'free');
        if ($key !== 'free' && $this->plan_ends_at && $this->plan_ends_at->isPast()) {
            return 'free';
        }

        return Plans::exists($key) ? $key : 'free';
    }

    /** Admins have no plan limits up to 10 people (a suspended admin is not an admin, so has their plan's). */
    public function hasNoLimits(): bool
    {
        return $this->isAdmin();
    }

    /** The plan in effect now, with its limits (see config/plans.php); an admin's is Plans::unlimited(). */
    public function currentPlan(): array
    {
        if ($this->hasNoLimits()) {
            return Plans::unlimited();
        }
        $key = $this->planKey();

        return $key === 'free' ? Plans::freeFor($this) : Plans::get($key);
    }

    public function planEndsAt(): ?CarbonInterface
    {
        return $this->planKey() === 'free' ? null : $this->plan_ends_at;
    }

    /** On a paid plan now, or an admin. */
    public function isPaying(): bool
    {
        return $this->planKey() !== 'free' || $this->hasNoLimits();
    }

    public function isSuspended(): bool
    {
        return $this->status === 'suspended';
    }

    /** The id DS AXIS knows this account by. */
    public function axisRef(): string
    {
        return 'u_'.$this->id;
    }

    public static function findByAxisRef(string $ref): ?self
    {
        return preg_match('/^u_(\d+)$/', $ref, $m) ? self::find((int) $m[1]) : null;
    }

    public function avatarUrl(): ?string
    {
        return MediaStorage::assetUrl($this->avatar_path);
    }

    /** Two-step sign-in is on (an authenticator app, codes by e-mail, or both). */
    public function hasTwoFactor(): bool
    {
        return $this->two_factor_confirmed_at !== null || $this->two_factor_email_at !== null;
    }

    public function firstName(): string
    {
        return explode(' ', trim($this->name))[0] ?: $this->name;
    }

    /**
     * The brand: the Studio's (lower thirds, frames, colours in the meeting room) and the
     * guest pages' (App\Support\JoinBrand): theme (a ready-made colour pair, or custom), pageStyle
     * (light | dark | brand), joinPages (use it on join, registration and booking pages) and goodbye (the picture
     * on the screen people see when they leave or the meeting ends: door, logo or a JoinBrand::GOODBYE_ICONS key).
     *
     * @return array{name: string, tagline: ?string, primary: string, accent: string, logoPath: ?string, theme: string, pageStyle: string, joinPages: bool, goodbye: string}
     */
    public function brandSettings(): array
    {
        return array_merge([
            'name' => $this->name,
            'tagline' => null,
            'primary' => '#FFD43B',
            'accent' => '#E67700',
            'logoPath' => null,
            'theme' => 'meetly',
            'pageStyle' => 'light',
            'joinPages' => true,
            'goodbye' => 'door',
        ], (array) $this->brand);
    }
}
