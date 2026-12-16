<?php

namespace App\Models;

use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements FilamentUser
{
    use HasFactory, Notifiable, HasRoles, SoftDeletes, HasApiTokens, TwoFactorAuthenticatable;

    protected $fillable = [
        'name', 'email', 'phone', 'password', 'date_of_birth', 'wedding_anniversary',
        'gender', 'graduating_set_id', 'house', 'country', 'city',
        'profession', 'bio', 'skills', 'social_links', 'avatar',
        'status', 'chapter_id', 'imported', 'account_claimed',
        'reviewed_by_id', 'reviewed_at',
        'imported_at', 'claimed_at',
    ];

    protected $hidden = [
        'password', 'remember_token',
        'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at',
    ];

    /**
     * Everything a User turns into when it is serialised, whether as itself or
     * as somebody's author, owner or uploader. Default deny: a new column stays
     * private until someone shares it on purpose, through publicProfile() or
     * ownProfile().
     */
    protected $visible = [
        'id', 'name', 'avatar', 'account_claimed', 'graduatingSet', 'chapter',
    ];

    /** The fields a member may see and change about themselves. */
    public const OWN_PROFILE_FIELDS = [
        'id', 'name', 'email', 'phone', 'date_of_birth', 'wedding_anniversary', 'gender',
        'graduating_set_id', 'chapter_id', 'country', 'city',
        'profession', 'bio', 'skills', 'social_links', 'avatar',
    ];

    /** Set and chapter decide what a member can read, so only an admin moves them once approved. */
    public const MEMBERSHIP_FIELDS = ['graduating_set_id', 'chapter_id'];

    public function membershipLocked(): bool
    {
        return $this->status === 'approved';
    }

    public function ownProfile(): array
    {
        return $this->only(self::OWN_PROFILE_FIELDS);
    }

    /**
     * This member as other members may see them, honouring their privacy
     * switches. The one place those switches are applied to a profile: web and
     * API both come here. Lists get the card; a single profile page adds the
     * contact details.
     *
     * Eager load profilePrivacy, graduatingSet and chapter when mapping a list.
     */
    public function publicProfile(bool $detailed = false): array
    {
        // A member who never opened the settings gets the defaults, without a
        // row being written just because somebody looked at them.
        $privacy = $this->profilePrivacy ?? new ProfilePrivacy;
        $shared = fn (string $switch, string $field) => $privacy->{$switch} ? $this->{$field} : null;

        $profile = [
            'id' => $this->id,
            'name' => $this->name,
            'avatar' => $this->avatar,
            'account_claimed' => $this->account_claimed,
            'graduating_set' => $this->graduatingSet?->only('id', 'name'),
            'chapter' => $this->chapter?->only('id', 'name'),
            'profession' => $shared('show_profession', 'profession'),
            'skills' => $shared('show_skills', 'skills'),
            'country' => $shared('show_location', 'country'),
            'city' => $shared('show_location', 'city'),
            // Opted into by switching it on, so the privacy switches do not apply.
            'services' => $this->serviceListing?->isLive() ? $this->serviceListing->publicData() : null,
            // Recognition, so shown whatever the privacy switches say.
            'badges' => app(\App\Services\BadgeAwards::class)->displayFor($this),
        ];

        if (! $detailed) {
            return $profile;
        }

        return $profile + [
            'bio' => $shared('show_profession', 'bio'),
            'email' => $shared('show_email', 'email'),
            'phone' => $shared('show_phone', 'phone'),
            'date_of_birth' => $shared('show_dob', 'date_of_birth'),
            'social_links' => $shared('show_social_links', 'social_links'),
        ];
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'date_of_birth' => 'date',
            'wedding_anniversary' => 'date',
            'skills' => 'array',
            'social_links' => 'array',
            'imported' => 'boolean',
            'account_claimed' => 'boolean',
            'imported_at' => 'datetime',
            'claimed_at' => 'datetime',
            'import_meta' => 'array',
            'claim_invited_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'email_opt_out_at' => 'datetime',
            'email_bounced_at' => 'datetime',
            'peer_reminded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // "Claimed" means a real person holds this account. Only imported
        // records start without one; anyone who signs up (web, app or admin
        // created) has joined from day one. Without this, self-signups showed
        // as "Not joined yet" and missed the verified tick.
        static::creating(function (User $user) {
            if (! $user->imported) {
                $user->account_claimed = true;
            }

            // How they came in (App\Support\JoinRoute). Sign-up paths set it;
            // imports are recognised here so every import path is covered.
            if ($user->joined_via === null && $user->imported) {
                $user->joined_via = \App\Support\JoinRoute::IMPORT;
            }
        });

        // A new address deserves a fresh start: an old bounce says nothing about it.
        static::saving(function (User $user) {
            if ($user->exists && $user->isDirty('email')) {
                $user->email_bounced_at = null;
            }
        });

        // Approval, rejection, a set change or claiming the account: look for the
        // member on the 2022/23 dues list, then re-work what they owe.
        static::saved(function (User $user) {
            $relevant = $user->wasChanged(['status', 'graduating_set_id', 'account_claimed', 'name'])
                || ($user->wasRecentlyCreated && $user->status === 'approved');

            if ($relevant) {
                $ledger = app(\App\Services\DuesLedger::class);
                if ($ledger->autoMatch($user) !== 'linked') {
                    $ledger->sync($user);
                }
            }
       
            // An invitee approved: the person who brought them in may have
            // reached a new recruiter badge.
            $nowApproved = $user->status === 'approved'
                && ($user->wasChanged(['status', 'invited_by_id']) || $user->wasRecentlyCreated);

            if ($nowApproved && $user->invited_by_id && ($inviter = User::find($user->invited_by_id))) {
                app(\App\Services\BadgeAwards::class)->syncRecruiter($inviter);
            }
        });
    }

    /** This member's personal invite code, made the first time it is needed. */
    public function ensureInviteCode(): string
    {
        if ($this->invite_code) {
            return $this->invite_code;
        }

        do {
            $code = strtolower(\Illuminate\Support\Str::random(8));
        } while (static::withTrashed()->where('invite_code', $code)->exists());

        // Not an edit to the account, so updated_at stays where it is.
        \Illuminate\Support\Facades\DB::table('users')->where('id', $this->id)->update(['invite_code' => $code]);
        $this->setAttribute('invite_code', $code)->syncOriginalAttribute('invite_code');

        return $code;
    }

    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_id');
    }

    public function invitees(): HasMany
    {
        return $this->hasMany(User::class, 'invited_by_id');
    }

    public function badges(): HasMany
    {
        return $this->hasMany(MemberBadge::class);
    }

    /**
     * Presence is "made an authenticated request recently" — the only claim a
     * page-based application can honestly make without a websocket.
     */
    public function isOnline(): bool
    {
        return $this->last_seen_at !== null
            && $this->last_seen_at->gt(now()->subMinutes((int) config('presence.online_minutes')));
    }

    /** One of: online, away, offline, never. */
    public function presence(): string
    {
        if ($this->last_seen_at === null) {
            return 'never';
        }

        if ($this->isOnline()) {
            return 'online';
        }

        return $this->last_seen_at->gt(now()->subMinutes((int) config('presence.away_minutes')))
            ? 'away'
            : 'offline';
    }

    public function scopeOnline(Builder $query): Builder
    {
        return $query->where('last_seen_at', '>', now()->subMinutes((int) config('presence.online_minutes')));
    }

    public function scopeSeenSince(Builder $query, $since): Builder
    {
        return $query->where('last_seen_at', '>=', $since);
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->hasRole(['super_admin', 'set_representative', 'chapter_head', 'content_moderator', 'finance_admin', 'loan_officer', 'loan_disburser'])
            || $this->coordinatedSets()->exists()
            || $this->loanProgramOfficerships()->exists();
    }

    /**
     * Sets this user coordinates, i.e. whose signups they may approve or reject.
     */
    public function coordinatedSets(): BelongsToMany
    {
        return $this->belongsToMany(Set::class, 'set_coordinators', 'user_id', 'set_id')->withTimestamps();
    }

    /**
     * The admin who approved or rejected this member.
     */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_id');
    }

    /**
     * Super admins review anyone; a set coordinator only their own sets' signups.
     * A member with no set at all is a super-admin-only case by design.
     */
    public function canReviewMember(User $member): bool
    {
        if ($this->hasRole('super_admin')) {
            return true;
        }

        if ($member->graduating_set_id === null) {
            return false;
        }

        // The coordinator pivot is the authority here, not the role, so a failed
        // role sync can never silently strip a coordinator of their own set.
        return $this->coordinatedSets()->whereKey($member->graduating_set_id)->exists();
    }

    public function graduatingSet(): BelongsTo
    {
        return $this->belongsTo(Set::class, 'graduating_set_id');
    }

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class);
    }

    public function serviceListing(): HasOne
    {
        return $this->hasOne(ServiceListing::class);
    }

    public function searchLogs(): HasMany
    {
        return $this->hasMany(SearchLog::class);
    }

    public function profilePrivacy(): HasOne
    {
        return $this->hasOne(ProfilePrivacy::class);
    }

    public function forumPosts(): HasMany
    {
        return $this->hasMany(ForumPost::class);
    }

    public function forumReplies(): HasMany
    {
        return $this->hasMany(ForumReply::class);
    }

    public function blogPosts(): HasMany
    {
        return $this->hasMany(BlogPost::class);
    }

    public function events(): BelongsToMany
    {
        return $this->belongsToMany(Event::class, 'event_rsvps')->withPivot('status', 'paid', 'payment_reference')->withTimestamps();
    }

    public function duesEntries(): HasMany
    {
        return $this->hasMany(DuesLedgerEntry::class);
    }

    public function duesOpeningRecord(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(DuesOpeningRecord::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function jobs(): HasMany
    {
        return $this->hasMany(AlumniJob::class);
    }

    public function businessListings(): HasMany
    {
        return $this->hasMany(BusinessListing::class);
    }

    public function galleryAlbums(): HasMany
    {
        return $this->hasMany(GalleryAlbum::class);
    }

    public function skillSharings(): HasMany
    {
        return $this->hasMany(SkillSharing::class);
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(UnikosaNotification::class);
    }

    public function candidacies(): HasMany
    {
        return $this->hasMany(Candidate::class);
    }

    public function loans(): HasMany
    {
        return $this->hasMany(Loan::class);
    }

    public function guarantorships(): HasMany
    {
        return $this->hasMany(LoanGuarantor::class);
    }

    /**
     * Loan funds this user holds an office in. As with coordinatedSets(), this
     * pivot — not the role — is the authority for what they may act on, so a
     * failed role sync cannot lock an officer out of their own fund.
     */
    public function loanProgramOfficerships(): BelongsToMany
    {
        return $this->belongsToMany(LoanProgram::class, 'loan_program_officers', 'user_id', 'loan_program_id')
            ->withPivot('id', 'role')
            ->withTimestamps();
    }

    public function isLoanOfficer(LoanProgram $program, ?string $role = null): bool
    {
        $query = $this->loanProgramOfficerships()->where('loan_programs.id', $program->id);

        if ($role !== null) {
            $query->wherePivot('role', $role);
        }

        return $query->exists();
    }
}
