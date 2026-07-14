<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Role;
use Illuminate\Http\Request;
use Inertia\Inertia;

class UserController extends Controller
{
    public function index()
    {
        $users = User::with('rol')
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($user) {
                return [
                    'id'              => $user->id,
                    'nombre'          => $user->nombre,
                    'apellido'        => $user->apellido,
                    'email'           => $user->email,
                    'rol'             => $user->rol ? $user->rol->nombre : 'Sin rol',
                    'rol_id'          => $user->rol_id,
                    'activo'          => $user->activo,
                    'ultima_conexion' => $user->ultima_conexion ? $user->ultima_conexion->diffForHumans() : null,
                ];
            });

        $roles = Role::all(['id', 'nombre']);

        return Inertia::render('Admin/Users/Index', [
            'users' => $users,
            'roles' => $roles,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'nombre'   => 'required|string|max:100',
            'apellido' => 'required|string|max:100',
            'email'    => 'required|email|unique:users,email',
            'password' => 'required|string|min:8',
            'rol_id'   => 'required|exists:roles,id',
        ]);

        User::create([
            'name'     => $validated['nombre'] . ' ' . $validated['apellido'],
            'nombre'   => $validated['nombre'],
            'apellido' => $validated['apellido'],
            'email'    => $validated['email'],
            'password' => bcrypt($validated['password']),
            'rol_id'   => $validated['rol_id'],
            'activo'   => true,
        ]);

        return redirect()->route('admin.users.index')->with('success', 'Usuario creado correctamente');
    }
}