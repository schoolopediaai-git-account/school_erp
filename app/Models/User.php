<?php

namespace App\Models;

use App\Models\Accounts\AccountCompany;
use App\Models\Concerns\RecordsActivity;
use App\Support\Access\Abilities;
use App\Support\Access\PhoneTokens;
use App\Support\Access\ViewAs;
use App\Support\Auth\DefaultPassword;
use App\Support\License\LicenseModules;
use Database\Factories\UserFactory;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Hash;
use Insidedigit\ErpLicence\License;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\PersonalAccessToken;

class User extends Authenticatable
{
    /**
     * HasApiTokens issues Sanctum personal access tokens for /api/v1 (ADR-003).
     * Screens do not use tokens - they use the session guard. Its tokenCan()
     * is wrapped below, for the licence.
     */
    use HasApiTokens {
        tokenCan as private tokenGrants;
    }

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, RecordsActivity;

    /**
     * What the token carries, less any module the licence has switched off
     * right now. A token is minted with what the school gave the person
     * before the licence (Abilities::granted), so the licence decides here,
     * per request, in both directions: a phone signed in before the fee
     * module went off still holds `fees.collect` but cannot use it, the same
     * moment the website loses the page; and a phone signed in while Smart
     * class was off can open the E-library the moment it is switched on, with
     * no new sign-in (Support\License\LicenseModules).
     *
     * A token minted before 1.25.1 had the licence applied at sign-in already;
     * it carries PhoneTokens::LICENCE_STRIPPED and is rewritten on first use.
     *
     * @return bool
     */
    public function tokenCan(string $ability)
    {
        // The app's Parent view (ViewAs): the token was minted for staff, so
        // it is read against the parent role's abilities instead - already
        // without the modules the licence has switched off.
        if (app(ViewAs::class)->isParent($this)) {
            return in_array($ability, Abilities::for($this), true);
        }

        $token = $this->currentAccessToken();

        if ($token instanceof PersonalAccessToken && $token->exists
            && in_array(PhoneTokens::LICENCE_STRIPPED, (array) $token->abilities, true)) {
            app(PhoneTokens::class)->renew($token, $this);
        }

        return $this->tokenGrants($ability)
            && ! LicenseModules::isOff($ability, app(License::class)->current()->disabledModules());
    }

    /**
     * A login holding the shared first password (DefaultPassword) must choose
     * its own (EnsurePasswordChanged). Any change of password to something
     * else clears that here, whichever screen or endpoint made it - so a
     * second "change password" path can never leave somebody locked on the
     * "Choose a new password" page.
     */
    protected static function booted(): void
    {
        static::saving(function (User $user) {
            // A reset to the shared password again keeps it set.
            if ($user->isDirty('password') && ! $user->isDirty('must_change_password') && $user->must_change_password
                && ! Hash::check(DefaultPassword::value(), (string) $user->password)) {
                $user->must_change_password = false;
            }
        });
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role_id',
    ];

    /**
     * What this account is allowed to be (ADR-004). Null means an account that
     * predates roles - it is treated as having none, never as having all.
     *
     * @return BelongsTo<Role, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function hasRole(string $code): bool
    {
        return $this->role?->code === $code;
    }

    public function isSuperAdmin(): bool
    {
        return $this->hasRole('super_admin');
    }

    /**
     * The accounts companies ticked for this user (AccountsContext). Super
     * admin and admin see every company without a tick.
     *
     * @return BelongsToMany<AccountCompany, $this>
     */
    public function accountCompanies(): BelongsToMany
    {
        return $this->belongsToMany(AccountCompany::class, 'account_company_user', 'user_id', 'company_id')->withTimestamps();
    }

    /** @return list<int> */
    public function accountCompanyIds(): array
    {
        return array_map('intval', $this->accountCompanies()->pluck('account_companies.id')->all());
    }

    /** @return HasOne<Staff, $this> */
    public function staff(): HasOne
    {
        return $this->hasOne(Staff::class);
    }

    /**
     * The parent this login belongs to, for a parent's login - which is how
     * it reaches their children and nobody else's (TeachingScope).
     *
     * @return HasOne<Guardian, $this>
     */
    public function guardian(): HasOne
    {
        return $this->hasOne(Guardian::class);
    }

    /**
     * The phones this login has the app on, for push notifications.
     *
     * @return HasMany<Device, $this>
     */
    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    /**
     * This user's to-do list: what they wrote, and what was handed to them.
     * One of the two ways in to Todo - see the model.
     *
     * @return HasMany<Todo, $this>
     */
    public function todos(): HasMany
    {
        return $this->hasMany(Todo::class);
    }

    /**
     * Tasks this user handed to somebody else. The other way in to Todo.
     *
     * @return HasMany<Todo, $this>
     */
    public function assignedTodos(): HasMany
    {
        return $this->hasMany(Todo::class, 'assigned_by');
    }

    /**
     * The session this user is working in. Null means "follow the school
     * default", which is exactly why switching affects nobody else.
     *
     * @return BelongsTo<AcademicSession, $this>
     */
    public function academicSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class);
    }

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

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
            // Theme & fonts - this person's own; AppearanceService only.
            'appearance' => 'array',
            'blocked_at' => 'datetime',
            'web_access' => 'boolean',
            'app_access' => 'boolean',
            'must_change_password' => 'boolean',
        ];
    }

    /**
     * Pages and actions where this person differs from their role.
     *
     * @return HasMany<UserAbility, $this>
     */
    public function abilityOverrides(): HasMany
    {
        return $this->hasMany(UserAbility::class);
    }

    /** Still on the shared first password: has to choose a new one before anything else. */
    public function mustChangePassword(): bool
    {
        return (bool) $this->must_change_password;
    }

    public function isBlocked(): bool
    {
        return $this->blocked_at !== null;
    }

    /** Whether this login may be used on the website right now. */
    public function canUseWeb(): bool
    {
        return ! $this->isBlocked() && $this->web_access !== false;
    }

    /** Whether this login may be used on the phone app right now. */
    public function canUseApp(): bool
    {
        return ! $this->isBlocked() && $this->app_access !== false;
    }
}
