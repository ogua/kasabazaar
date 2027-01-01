<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\UserStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasWhatsappConsent;
use App\Services\Audit\Audit;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements FilamentUser, HasTenants
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use Auditable, HasApiTokens, HasFactory, HasUuids, HasWhatsappConsent, Notifiable;

    use HasRoles;

    protected static string $auditLog = 'access';

    /** @var list<string> */
    protected static array $auditHighRisk = ['email', 'phone', 'status', 'role', 'client_id', 'investor_id', 'vendor_id', 'branch_id'];

    protected static function booted(): void
    {
        // The password itself is never recorded, so a password-only change would leave no
        // entry at all — record it as its own security event instead.
        static::updated(function (User $user): void {
            if ($user->wasChanged('password')) {
                $byOwner = (string) auth()->id() === (string) $user->getKey();

                Audit::security(
                    'password_changed',
                    $byOwner ? "{$user->name} changed their password" : "Password of {$user->name} was changed",
                    $user,
                    ['by_owner' => $byOwner],
                    true,
                );
            }
        });
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $guarded = [];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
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
            'status' => UserStatus::class,
            'is_guest' => 'boolean',
        ];
    }

    /**
     * The address this person actually reads. A guest buyer's `email` is a unique
     * placeholder (so it never collides with a real account); theirs is `guest_email`.
     */
    public function contactEmail(): ?string
    {
        return $this->guest_email ?: $this->email;
    }

    public function routeNotificationForMail(mixed $notification = null): ?string
    {
        return $this->contactEmail();
    }

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function getTenants(Panel $panel): Collection
    {
        return $this->branches;
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return $this->branches()->whereKey($tenant)->exists();
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->status === UserStatus::Active;
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    public function investor(): BelongsTo
    {
        return $this->belongsTo(Investor::class, 'investor_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id');
    }

    public function staff(): HasOne
    {
        return $this->hasOne(Staff::class, 'user_id');
    }

    public function wishlist(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Wishlist::class);
    }

    public function productReviews(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ProductReview::class);
    }
}
