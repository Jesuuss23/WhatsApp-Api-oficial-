<?php

namespace App\Http\Controllers;
use Illuminate\Http\Request; 
use App\Models\User;

class UserController extends Controller
{
public function deliveryUsers()
{
    $role = \App\Models\Role::where('nombre', 'Repartidor')->first();
    if ($role) {
        $users = User::where('rol_id', $role->id)->get(['id', 'name']);
    } else {
        $users = collect();
    }
    return response()->json($users);
}
    public function searchUsers(Request $request)
    {
        $q = $request->query('q');
        $users = User::where('name', 'like', "%{$q}%")
                    ->orWhere('email', 'like', "%{$q}%")
                    ->limit(20)
                    ->get(['id', 'name', 'email']);
        return response()->json($users);
    }
}