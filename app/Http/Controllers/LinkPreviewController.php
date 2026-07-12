<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class LinkPreviewController extends Controller
{
    public function show(Request $request)
    {
        $url = $request->query('url');
        if (!$url || !filter_var($url, FILTER_VALIDATE_URL)) {
            return response()->json(['error' => 'URL inválida'], 400);
        }

        try {
            $response = Http::timeout(5)->get($url);
            $html = $response->body();

            $title = $this->getMetaTag($html, 'og:title') 
                     ?? $this->getTitle($html) 
                     ?? parse_url($url, PHP_URL_HOST);
            
            $description = $this->getMetaTag($html, 'og:description') ?? null;
            $image = $this->getMetaTag($html, 'og:image') ?? null;
            $domain = parse_url($url, PHP_URL_HOST);

            return response()->json([
                'title'       => $title,
                'description' => $description,
                'image'       => $image,
                'domain'      => $domain,
            ]);
        } catch (\Exception $e) {
            return response()->json(['error' => 'No se pudo obtener vista previa'], 500);
        }
    }

    private function getMetaTag(string $html, string $property): ?string
    {
        preg_match('/<meta[^>]+property="' . $property . '"[^>]+content="([^"]+)"/i', $html, $matches);
        if (empty($matches)) {
            preg_match('/<meta[^>]+content="([^"]+)"[^>]+property="' . $property . '"/i', $html, $matches);
        }
        return $matches[1] ?? null;
    }

    private function getTitle(string $html): ?string
    {
        preg_match('/<title>([^<]+)<\/title>/i', $html, $matches);
        return $matches[1] ?? null;
    }
}