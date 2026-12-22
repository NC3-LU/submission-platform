<?php

namespace App\Models;

use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Jetstream\HasProfilePhoto;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements FilamentUser, MustVerifyEmail
{
    use HasApiTokens;
    use HasFactory;
    use HasProfilePhoto;
    use Notifiable;
    use TwoFactorAuthenticatable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_recovery_codes',
        'two_factor_secret',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var array<int, string>
     */
    protected $appends = [
        'profile_photo_url',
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
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn (User $user) => $user->ensureOwnershipTransferred());
    }

    public function ensureOwnershipTransferred(): void
    {
        if ($this->forms()->exists()) {
            throw ValidationException::withMessages([
                'ownership' => 'Transfer your forms to another owner before deleting this account. Existing submissions must be preserved.',
            ]);
        }
    }

    public function forms(): HasMany
    {
        return $this->hasMany(Form::class);
    }

    /**
     * An account linked to single sign-on has no local password while single
     * sign-on is on, so that disabling the user at the identity provider
     * locks them out here too.
     */
    public function usesSingleSignOnOnly(): bool
    {
        return $this->oidc_sub !== null && config('sso.enabled');
    }

    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        // Sent to nobody, and the page answers as usual, so it does not
        // reveal which accounts are linked.
        if ($this->usesSingleSignOnOnly()) {
            return;
        }

        parent::sendPasswordResetNotification($token);
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function appointedForms()
    {
        return $this->belongsToMany(Form::class)
            ->withPivot('can_edit')
            ->withTimestamps();
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return str_ends_with($this->email, '@nc3.lu') && $this->hasVerifiedEmail() && $this->role == 'admin';
        // return str_ends_with($this->email, '@nc3.lu') && $this->role == "admin";
        // return 1;
    }
}
