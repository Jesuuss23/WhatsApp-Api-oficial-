<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $me = $request->user();
        $manageable = $me->manageableRoles();
        $users = User::with('rol')
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(fn (User $user) => [
                'id'              => $user->id,
                'nombre'          => $user->nombre,
                'apellido'        => $user->apellido,
                'email'           => $user->email,
                'rol'             => $user->rol?->nombre ?? 'Sin rol',
                'rol_id'          => $user->rol_id,
                'activo'          => $user->activo,
                'two_factor'      => $user->hasTwoFactor(),
                'ultima_conexion' => $user->ultima_conexion?->diffForHumans(),
                // Un Administrador ve a los administradores pero no puede editarlos.
                'editable'        => $manageable->contains('id', $user->rol_id),
            ]);

        return Inertia::render('Admin/Users/Index', [
            'users' => $users,
            'roles' => $manageable,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'nombre'   => ['required', 'string', 'max:100'],
            'apellido' => ['required', 'string', 'max:100'],
            'email'    => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', Password::defaults()],
            'rol_id'   => ['required', Rule::in($request->user()->manageableRoles()->pluck('id')->all())],
        ], ['rol_id.in' => 'No puedes asignar ese rol. Solo el Superadministrador crea administradores.']);

        $user = User::create([
            'name'     => $validated['nombre'].' '.$validated['apellido'],
            'nombre'   => $validated['nombre'],
            'apellido' => $validated['apellido'],
            'email'    => $validated['email'],
            'password' => $validated['password'],
            'rol_id'   => $validated['rol_id'],
            'activo'   => true,
        ]);

        Audit::log('user.created', $user, [
            'email' => $user->email,
            'rol_id' => $user->rol_id,
        ]);

        return redirect()->route('admin.users.index')->with('success', 'Usuario creado correctamente');
    }

    public function update(Request $request, User $user)
    {
        abort_unless($request->user()->canManageUser($user) || $user->is($request->user()), 403, 'Solo el Superadministrador puede editar administradores.');

        $validated = $request->validate([
            'nombre'   => ['required', 'string', 'max:100'],
            'apellido' => ['required', 'string', 'max:100'],
            'email'    => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['nullable', 'string', Password::defaults()],
            'rol_id'   => ['required', 'exists:roles,id'],
            'activo'   => ['required', 'boolean'],
        ]);
        if ((int) $validated['rol_id'] !== (int) $user->rol_id && ! $request->user()->manageableRoles()->contains('id', (int) $validated['rol_id'])) {
            return back()->withErrors(['rol_id' => 'No puedes asignar ese rol. Solo el Superadministrador crea administradores.']);
        }

        // Un administrador no puede quitarse a sí mismo el acceso por error.
        if ($user->is($request->user()) && (! $validated['activo'] || (int) $validated['rol_id'] !== (int) $user->rol_id)) {
            return back()->withErrors(['rol_id' => 'No puedes desactivarte ni cambiar tu propio rol.']);
        }

        $user->fill([
            'name'     => $validated['nombre'].' '.$validated['apellido'],
            'nombre'   => $validated['nombre'],
            'apellido' => $validated['apellido'],
            'email'    => $validated['email'],
            'rol_id'   => $validated['rol_id'],
            'activo'   => $validated['activo'],
        ]);

        if (! empty($validated['password'])) {
            $user->password = $validated['password'];
        }

        $user->save();

        // Al desactivar o cambiar la contraseña se cierran sus sesiones abiertas.
        if (! $user->activo || ! empty($validated['password'])) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        Audit::log('user.updated', $user, Audit::diff($user));

        return redirect()->route('admin.users.index')->with('success', 'Usuario actualizado correctamente');
    }
}
