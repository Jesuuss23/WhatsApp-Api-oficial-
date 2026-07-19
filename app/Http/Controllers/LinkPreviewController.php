<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Services\LinkPreviewService;

class LinkPreviewController extends Controller
{
    public function __construct(private LinkPreviewService $linkPreviewService)
    {
    }

    public function show(Request $request, LinkPreviewService $service)
    {
        $url = $request->query('url');
        if (!$url || !filter_var($url, FILTER_VALIDATE_URL)) {
            return response()->json(['error' => 'URL inválida'], 400);
        }

        $preview = $service->fetch($url);
        if (!$preview) {
            return response()->json(['error' => 'No se pudo obtener vista previa'], 500);
        }

        return response()->json($preview);
    }
}