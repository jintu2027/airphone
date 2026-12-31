<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tenant extends Model
{
    protected $table = 'tenants';

    public $timestamps = false;

    protected $fillable = ['name', 'status', 'created_at'];

    public function administrators(): HasMany
    {
        return $this->hasMany(AdminUser::class, 'tenant_id');
    }
}
