<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Support\Roles;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements FilamentUser, HasTenants
{
    /** @use HasFactory<UserFactory> */
    use Auditable, HasFactory, HasRoles, Notifiable;

    protected $attributes = ['is_active' => true, 'is_super_admin' => false];

    protected $fillable = ['name', 'email', 'password', 'is_active'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_super_admin' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** Entreprises auxquelles l'utilisateur appartient (appartenance active). */
    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class)
            ->withPivot('is_active')
            ->withTimestamps()
            ->wherePivot('is_active', true)
            ->where('tenants.is_active', true);
    }

    public function belongsToTenant(Tenant|int $tenant): bool
    {
        $id = $tenant instanceof Tenant ? $tenant->getKey() : $tenant;

        return $this->tenants()->whereKey($id)->exists();
    }

    public function isSuperAdmin(): bool
    {
        return (bool) $this->is_super_admin;
    }

    // --- Filament -----------------------------------------------------------

    public function canAccessPanel(Panel $panel): bool
    {
        // Un gérant peut se connecter depuis /app/login : RedirectFieldUsers l'envoie ensuite
        // vers /gerant sans jamais lui ouvrir l'administration.
        return $this->is_active;
    }

    /**
     * Vrai si l'utilisateur n'a que le rôle Gérant (dans toutes ses entreprises) : il travaille
     * dans l'espace /gerant et n'a pas accès à l'administration.
     */
    public function isFieldOnly(): bool
    {
        if ($this->isSuperAdmin()) {
            return false;
        }

        $roles = DB::table(config('permission.table_names.model_has_roles'))
            ->join(config('permission.table_names.roles'), 'roles.id', '=', 'role_id')
            ->where('model_type', $this->getMorphClass())->where('model_id', $this->id)
            ->distinct()->pluck('roles.name');

        return $roles->isNotEmpty() && $roles->every(fn ($r) => $r === Roles::GERANT);
    }

    public function getTenants(Panel $panel): Collection
    {
        return $this->tenants;
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return $tenant instanceof Tenant && $this->belongsToTenant($tenant);
    }
}
