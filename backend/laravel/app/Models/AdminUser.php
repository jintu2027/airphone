<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;

class AdminUser extends Authenticatable
{
    use HasApiTokens;

    protected $table = 'admin_users';

    protected $fillable = [
        'name', 'email', 'password', 'tenant_id',
        'is_super_admin', 'is_active', 'mfa_enabled',
    ];

    protected $hidden = [
        'password', 'remember_token', 'mfa_secret', 'mfa_recovery_codes',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_super_admin' => 'boolean',
            'is_active' => 'boolean',
            'mfa_enabled' => 'boolean',
            'mfa_secret' => 'encrypted',
            'mfa_recovery_codes' => 'encrypted:array',
            'last_login_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function hasPermission(string $permission, ?int $tenantId = null): bool
    {
        if ($this->is_super_admin) {
            return true;
        }

        if ($tenantId === null || (int) $this->tenant_id !== $tenantId) {
            return false;
        }

        return DB::table('admin_user_roles')
            ->join('admin_role_permissions', 'admin_role_permissions.role_id', '=', 'admin_user_roles.role_id')
            ->join('admin_permissions', 'admin_permissions.id', '=', 'admin_role_permissions.permission_id')
            ->where('admin_user_roles.admin_user_id', $this->id)
            ->where('admin_user_roles.tenant_id', $tenantId)
            ->where('admin_permissions.code', $permission)
            ->exists();
    }
}
