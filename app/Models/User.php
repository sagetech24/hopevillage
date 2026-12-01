<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Jetstream\HasProfilePhoto;
use Laravel\Jetstream\HasTeams;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasApiTokens;

    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory;

    use HasProfilePhoto;
    use HasRoles;
    use HasTeams;
    use Notifiable;
    use SoftDeletes;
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
        'whatsapp_number',
        'phone_verified_at',
        'user_type',
        'fin',
        'age',
        'gender',
        'type_of_work',
        'qr_code',
        'is_verified',
        'total_points',
        'lifetime_points',
        'current_merchant_id',
        'referred_by_user_id',
        'singpass_sub',
        'singpass_uuid',
        'singpass_verified_at',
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

    protected static function booted(): void
    {
        // A user created with a starting balance has "earned" that balance, so
        // lifetime points (used for ranking) default to it unless set explicitly.
        static::creating(function (User $user) {
            if (! array_key_exists('lifetime_points', $user->getAttributes())) {
                $user->lifetime_points = (int) ($user->total_points ?? 0);
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_verified' => 'boolean',
            'singpass_verified_at' => 'datetime',
        ];
    }

    /**
     * Check if user is admin
     */
    public function isAdmin(): bool
    {
        return $this->user_type === 'admin';
    }

    /**
     * Hard-coded superadmin allowlist (same emails used for Administrator Users).
     *
     * @return array<int, string>
     */
    public static function superAdminEmails(): array
    {
        return [
            '+6584533959@hopevillage-user.sg',
            'marnelle24@gmail.com',
            'marnelle.apat@biblesociety.sg',
            'karl.godinez@biblesociety.sg',
        ];
    }

    /**
     * Whether this user is a superadmin (email allowlist).
     */
    public function isSuperAdmin(): bool
    {
        return in_array($this->email, static::superAdminEmails(), true);
    }

    /**
     * Whether this admin may open and update Admin User Permissions.
     */
    public function canAccessUserPermissions(): bool
    {
        if (! $this->isAdmin()) {
            return false;
        }

        return $this->isSuperAdmin() || $this->can('update_user_permissions');
    }

    /**
     * Whether this admin may update a member's mobile number.
     */
    public function canUpdateMemberMobileNumber(): bool
    {
        if (! $this->isAdmin()) {
            return false;
        }

        return $this->isSuperAdmin() || $this->can('can_update_mobile_number_of_member');
    }

    /**
     * Check if user is member
     */
    public function isMember(): bool
    {
        return $this->user_type === 'member';
    }

    /**
     * Check if user is merchant user
     */
    public function isMerchantUser(): bool
    {
        return $this->user_type === 'merchant_user';
    }

    /**
     * Whether this admin may open any marketplace admin screens (items list, orders, etc.).
     * Any explicit marketplace.* permission counts; Cashier uses canAccessMarketplaceCashier().
     */
    public function canAccessAdminMarketplace(): bool
    {
        return $this->hasAnyPermission(
            'marketplace.view',
            'marketplace.profile',
            'marketplace.create',
            'marketplace.edit',
            'marketplace.delete',
        );
    }

    /**
     * Whether this admin may use the Marketplace Cashier checkout page.
     */
    public function canAccessMarketplaceCashier(): bool
    {
        return $this->can('can_access_marketplace_cashier')
            || $this->can('marketplace.edit');
    }

    // Relationships
    public function merchants(): BelongsToMany
    {
        return $this->belongsToMany(Merchant::class, 'merchant_user')
            ->withPivot('is_default')
            ->withTimestamps();
    }

    public function vouchers(): BelongsToMany
    {
        return $this->belongsToMany(Voucher::class)
            ->withPivot(['status', 'claimed_at', 'redeemed_at'])
            ->withTimestamps();
    }

    public function adminVouchers(): BelongsToMany
    {
        return $this->belongsToMany(AdminVoucher::class, 'user_admin_voucher')
            ->withPivot([
                'status',
                'claimed_at',
                'redeemed_at',
                'redeemed_at_merchant_id',
                'voided_at',
                'voided_by',
                'void_reason',
                'points_refunded',
            ])
            ->withTimestamps();
    }

    /**
     * Whether this member currently holds a non-voided admin voucher assignment.
     */
    public function hasActiveAdminVoucher(int $adminVoucherId): bool
    {
        return $this->adminVouchers()
            ->where('admin_vouchers.id', $adminVoucherId)
            ->wherePivotIn('status', ['claimed', 'redeemed'])
            ->exists();
    }

    /**
     * Attach or reactivate (from voided) an admin voucher as claimed.
     *
     * @param  array{status?: string, claimed_at?: mixed, redeemed_at?: mixed, redeemed_at_merchant_id?: mixed}  $attributes
     */
    public function claimAdminVoucherAssignment(AdminVoucher $adminVoucher, array $attributes = []): void
    {
        $pivot = array_merge([
            'status' => 'claimed',
            'claimed_at' => now(),
            'redeemed_at' => null,
            'redeemed_at_merchant_id' => null,
            'voided_at' => null,
            'voided_by' => null,
            'void_reason' => null,
            'points_refunded' => 0,
        ], $attributes);

        $existing = $this->adminVouchers()
            ->where('admin_vouchers.id', $adminVoucher->id)
            ->first();

        if ($existing) {
            $this->adminVouchers()->updateExistingPivot($adminVoucher->id, $pivot);

            return;
        }

        $this->adminVouchers()->attach($adminVoucher->id, $pivot);
    }

    /**
     * Count of active, valid vouchers (merchant + admin) not yet claimed or redeemed by this member
     * and visible to this member based on voucher visibility_to_type_of_work.
     */
    public function getClaimableVouchersCount(): int
    {
        $merchantCount = Voucher::valid()
            ->whereDoesntHave('users', fn ($q) => $q->where('users.id', $this->id))
            ->get(['id', 'visibility_to_type_of_work'])
            ->filter(fn (Voucher $voucher) => $voucher->isVisibleToMember($this))
            ->count();

        $adminCount = AdminVoucher::valid()
            ->whereDoesntHave('users', function ($q) {
                $q->where('users.id', $this->id)
                    ->whereIn('user_admin_voucher.status', ['claimed', 'redeemed']);
            })
            ->get(['id', 'visibility_to_type_of_work'])
            ->filter(fn (AdminVoucher $voucher) => $voucher->isVisibleToMember($this))
            ->count();

        return $merchantCount + $adminCount;
    }

    public function defaultMerchant()
    {
        return $this->merchants()->wherePivot('is_default', true)->first();
    }

    public function currentMerchant()
    {
        // Check session first (for immediate updates)
        $sessionMerchantId = session('current_merchant_id');
        if ($sessionMerchantId && $this->merchants()->where('merchants.id', $sessionMerchantId)->exists()) {
            return $this->merchants()->where('merchants.id', $sessionMerchantId)->first();
        }

        // Fall back to database value
        if ($this->current_merchant_id) {
            $merchant = $this->merchants()->where('merchants.id', $this->current_merchant_id)->first();
            if ($merchant) {
                return $merchant;
            }
        }

        // Fall back to default merchant
        $default = $this->defaultMerchant();
        if ($default) {
            // Update current_merchant_id to default if not set
            if (! $this->current_merchant_id) {
                $this->update(['current_merchant_id' => $default->id]);
            }

            return $default;
        }

        // Last resort: first merchant
        $first = $this->merchants()->first();
        if ($first && ! $this->current_merchant_id) {
            $this->update(['current_merchant_id' => $first->id]);
        }

        return $first;
    }

    public function setCurrentMerchant($merchantId)
    {
        // Verify user has access to this merchant
        if ($this->merchants()->where('merchants.id', $merchantId)->exists()) {
            $this->update(['current_merchant_id' => $merchantId]);
            session(['current_merchant_id' => $merchantId]);

            return true;
        }

        return false;
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function memberActivities(): HasMany
    {
        return $this->hasMany(MemberActivity::class);
    }

    public function pointLogs(): HasMany
    {
        return $this->hasMany(PointLog::class);
    }

    public function marketplaceOrders(): HasMany
    {
        return $this->hasMany(MarketplaceOrder::class);
    }

    public function eventRegistrations(): HasMany
    {
        return $this->hasMany(EventRegistration::class);
    }

    public function createdEvents(): HasMany
    {
        return $this->hasMany(Event::class, 'created_by');
    }

    public function createdPrograms(): HasMany
    {
        return $this->hasMany(Program::class, 'created_by');
    }

    /**
     * Get the user who referred this member
     */
    public function referredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referred_by_user_id');
    }

    /**
     * Get all members referred by this user
     */
    public function referrals(): HasMany
    {
        return $this->hasMany(User::class, 'referred_by_user_id');
    }

    /**
     * Get the referral link for this member
     */
    public function getReferralLinkAttribute(): string
    {
        if (! $this->qr_code) {
            return '';
        }

        return url('/register?ref='.$this->qr_code);
    }
}
