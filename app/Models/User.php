<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\SoftDeletes;

class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, SoftDeletes;

    private ?array $resolvedPermissionMap = null;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'role_id',
        'brand_id',
        'multiple_brands_enabled',
        'team_id',
        'first_name',
        'last_name',
        'department',
        'work_type',
        'email',
        'phone_number',
        'email_signature_enabled',
        'email_signature_name',
        'email_signature_title',
        'email_signature_contact_number',
        'email_signature_html',
        'hris_employee_id',
        'reports_to_hris_employee_id',
        'service_commission_percent',
        'commission_profile_id',
        'markup_commission_percent',
        'commission_threshold_amount',
        'is_commission_threshold_exempt',
        'is_markup_limit_exempt',
        'is_commission_eligible',
        'enable_end_of_shift_report',
        'profile_photo_path',
        'password',
        'password_created_at',
        'invitation_expires_at',
        'suspended_at',
        'suspended_by',
        'suspension_reason',
    ];

    public function role()
    {
        return $this->belongsTo(Role::class);
    }

    public function brand()
    {
        return $this->belongsTo(Brand::class);
    }

    public function accessibleBrands()
    {
        return $this->belongsToMany(Brand::class, 'brand_user')->withPivot('email');
    }

    public function emailForBrand(?int $brandId): ?string
    {
        if ($this->multiple_brands_enabled) {
            $email = $this->accessibleBrands->firstWhere('id', $brandId)?->pivot?->email;
            if ($email) return $email;
        }
        return (int) $this->brand_id === $brandId ? $this->email : null;
    }

    public function routeNotificationForMail($notification): string
    {
        $brandId = method_exists($notification, 'brandId') ? $notification->brandId() : null;
        return ($brandId ? $this->emailForBrand($brandId) : null) ?? $this->email;
    }

    public function emailAccounts()
    {
        return $this->hasMany(EmailAccount::class);
    }

    public function team()
    {
        return $this->belongsTo(Team::class);
    }

    public function commissionProfile()
    {
        return $this->belongsTo(CommissionProfile::class);
    }

    public function managedTeams()
    {
        return $this->hasMany(Team::class, 'manager_id');
    }

    public function ledTeams()
    {
        return $this->hasMany(Team::class, 'team_leader_id');
    }

    public function permissionOverrides()
    {
        return $this->belongsToMany(Permission::class)->withPivot('effect')->withTimestamps();
    }

    public function allowedPermissionOverrides()
    {
        return $this->permissionOverrides()->wherePivot('effect', 'allow');
    }

    public function deniedPermissionOverrides()
    {
        return $this->permissionOverrides()->wherePivot('effect', 'deny');
    }

    public function hasPermission(string $permission): bool
    {
        return $this->resolvedPermissionMap()[$permission] ?? false;
    }

    private function resolvedPermissionMap(): array
    {
        if ($this->resolvedPermissionMap !== null) {
            return $this->resolvedPermissionMap;
        }

        $rolePermissionKeys = $this->role
            ? $this->role->permissionRecords()->pluck('key')->all()
            : [];

        $permissions = array_fill_keys($rolePermissionKeys, true);

        $this->permissionOverrides()
            ->select('permissions.key', 'permission_user.effect')
            ->get()
            ->each(function (Permission $permission) use (&$permissions) {
                $permissions[$permission->key] = $permission->pivot->effect === 'allow';
            });

        return $this->resolvedPermissionMap = $permissions;
    }

    public function verificationQueueLeads()
    {
        return $this->hasMany(Lead::class, 'verification_assigned_to');
    }

    public function assignedLeads()
    {
        return $this->hasMany(Lead::class, 'assigned_to');
    }

    public function minedLeads()
    {
        return $this->hasMany(Lead::class, 'created_by')->where('lead_source', 'mined');
    }

    public function canManageDirectLeads(): bool
    {
        return in_array(strtolower((string) $this->role?->name), [
            'admin', 'ceo', 'coo', 'chief executive officer', 'chief operating officer',
        ], true);
    }

    public function verifiedLeads()
    {
        return $this->hasMany(Lead::class, 'verified_by');
    }

    public function assignedProductionProjects()
    {
        return $this->hasMany(ProductionProject::class, 'assigned_to');
    }

    public function endOfShiftReports()
    {
        return $this->hasMany(EndOfShiftReport::class);
    }

    public function receivedEndOfShiftReports()
    {
        return $this->hasMany(EndOfShiftReport::class, 'report_to_user_id');
    }

    public function hrisDirectReports()
    {
        return $this->hasMany(User::class, 'reports_to_hris_employee_id', 'hris_employee_id');
    }

    public function reportsToUser()
    {
        return $this->belongsTo(User::class, 'reports_to_hris_employee_id', 'hris_employee_id');
    }

    public function fulfillmentProjects()
    {
        return $this->hasMany(ProductionProject::class, 'fulfillment_officer_id');
    }

    public function suspendedBy()
    {
        return $this->belongsTo(User::class, 'suspended_by');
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
            'password_created_at' => 'datetime',
            'invitation_expires_at' => 'datetime',
            'suspended_at' => 'datetime',
            'service_commission_percent' => 'decimal:2',
            'commission_profile_id' => 'integer',
            'markup_commission_percent' => 'decimal:2',
            'commission_threshold_amount' => 'decimal:2',
            'is_commission_threshold_exempt' => 'boolean',
            'is_markup_limit_exempt' => 'boolean',
            'is_commission_eligible' => 'boolean',
            'enable_end_of_shift_report' => 'boolean',
            'email_signature_enabled' => 'boolean',
            'multiple_brands_enabled' => 'boolean',
            'password' => 'hashed',
        ];
    }
}
