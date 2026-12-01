<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Api\JsonSchema;
use Illuminate\Http\Request;

class MetaController extends Controller
{
    public function me(Request $request)
    {
        $client = $request->user();
        $token = $client->currentAccessToken();

        return response()->json(['data' => [
            'client' => $client->name,
            'abilities' => $token->abilities,
            'token_expires_at' => $token->expires_at?->toIso8601String(),
        ]]);
    }

    public function schema(string $name)
    {
        $path = JsonSchema::path($name) ?? abort(404, 'Ese esquema no existe.');

        return response()->file($path, ['Content-Type' => 'application/schema+json']);
    }
}
