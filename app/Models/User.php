<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Notifications\Notifiable;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;

class User extends Authenticatable implements PasskeyUser
{
    use HasFactory, Notifiable, PasskeyAuthenticatable;

    protected $fillable = [
        'name',
        'nombre',
        'apellido',
        'email',
        'password',
        'rol_id',
        'activo',
        'ultima_conexion',
        'ultima_actividad',
        'esta_en_linea',
        'muted_alert_types',
        'alert_sound',
        'chat_shift',
        'max_open_chats',
        'chat_paused_at',
        'last_chat_assigned_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'google_id',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'esta_en_linea' => 'boolean',
            'activo' => 'boolean',
            'ultima_conexion' => 'datetime',
            'ultima_actividad' => 'datetime',
            'muted_alert_types' => 'array',
            'alert_sound' => 'boolean',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'backup_email_verified_at' => 'datetime',
            'chat_shift' => 'array',
            'max_open_chats' => 'integer',
            'chat_paused_at' => 'datetime',
            'last_chat_assigned_at' => 'datetime',
        ];
    }

    public function hasTwoFactor(): bool
    {
        return $this->two_factor_confirmed_at !== null && filled($this->two_factor_secret);
    }

    /** Su rol obliga a usar el segundo factor (config/security.php). */
    public function requiresTwoFactor(): bool
    {
        // El Superadministrador siempre, aunque TWO_FACTOR_ROLES no lo nombre.
        return $this->isSuperAdmin() || $this->hasAnyRole((array) config('security.two_factor_roles'));
    }

    public function rol()
    {
        return $this->belongsTo(Role::class, 'rol_id');
    }

    public function roleName(): ?string
    {
        return $this->rol?->nombre;
    }

    public function isSuperAdmin(): bool
    {
        return $this->roleName() !== null && $this->roleName() === config('permissions.super_role');
    }

    /** Superadministrador o Administrador. */
    public function isAdmin(): bool
    {
        return $this->isSuperAdmin() || $this->roleName() === config('permissions.admin_role');
    }

    /**
     * Roles que este usuario puede asignar o editar en el panel de usuarios.
     * Solo el Superadministrador gestiona administradores.
     *
     * @return \Illuminate\Support\Collection<int, Role>
     */
    public function manageableRoles()
    {
        $roles = Role::orderBy('nombre')->get(['id', 'nombre']);
        if ($this->can('admins.manage')) {
            return $roles;
        }

        return $roles->reject(fn (Role $r) => in_array($r->nombre, [config('permissions.super_role'), config('permissions.admin_role')], true))->values();
    }

    public function canManageUser(User $other): bool
    {
        return $this->manageableRoles()->contains('id', $other->rol_id);
    }

    /**
     * @param  array<int, string>  $roles
     */
    public function hasAnyRole(array $roles): bool
    {
        return $this->roleName() !== null && in_array($this->roleName(), $roles, true);
    }

    /**
     * Permisos efectivos del usuario (para el menú del panel).
     *
     * @return array<int, string>
     */
    public function abilities(): array
    {
        return collect(array_keys(config('permissions.abilities', [])))
            ->filter(fn (string $ability) => $this->can($ability))
            ->values()
            ->all();
    }
    public function internalConversations()
    {
        return $this->belongsToMany(InternalConversation::class, 'internal_conversation_user');
    }
    public function orders()
    {
        return $this->hasMany(Order::class, 'repartidor_id');
    }

    public function conversations()
    {
        return $this->hasMany(Conversation::class);
    }

    public function pushSubscriptions()
    {
        return $this->hasMany(PushSubscription::class);
    }

    /** Correo de respaldo, solo si ya se confirmó. */
    public function verifiedBackupEmail(): ?string
    {
        return $this->backup_email && $this->backup_email_verified_at ? $this->backup_email : null;
    }

    /** Los avisos de seguridad llegan también al correo de respaldo. */
    public function routeNotificationForMail($notification = null): array|string|null
    {
        $backup = $this->verifiedBackupEmail();

        return $backup && $notification instanceof \App\Notifications\SecurityNotice
            ? [$this->email, $backup]
            : $this->email;
    }

    public function trustedDevices()
    {
        return $this->hasMany(TrustedDevice::class);
    }

    public function mutes(string $alertType): bool
    {
        return in_array($alertType, $this->muted_alert_types ?? [], true);
    }
}
