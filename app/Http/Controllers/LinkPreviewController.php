<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class LinkPreviewController extends Controller
{
    public function show(Request $request)
    {
        $url = $request->query('url');
        if (!$url || !filter_var($url, FILTER_VALIDATE_URL)) {
            return response()->json(['error' => 'URL inválida'], 400);
        }

        // Caché de 6 horas: evita re-scrapear la misma URL en cada render y reduce el riesgo de bloqueo por rate limiting
        $cacheKey = 'link_preview:' . md5($url);

        $data = Cache::remember($cacheKey, now()->addHours(6), function () use ($url) {
            try {
                $response = Http::withHeaders([
                        'User-Agent'      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
                        'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                        'Accept-Language' => 'es-ES,es;q=0.9,en;q=0.8',
                    ])
                    ->timeout(6)
                    ->get($url);

                if ($response->failed()) {
                    Log::info('Link preview: request falló', ['url' => $url, 'status' => $response->status()]);
                    return null;
                }

                $html = $response->body();

                $title = $this->getMetaTag($html, 'og:title')
                         ?? $this->getMetaTag($html, 'twitter:title')
                         ?? $this->getTitle($html)
                         ?? parse_url($url, PHP_URL_HOST);

                $description = $this->getMetaTag($html, 'og:description')
                               ?? $this->getMetaTag($html, 'twitter:description');

                $image = $this->getMetaTag($html, 'og:image')
                         ?? $this->getMetaTag($html, 'twitter:image');

                $domain = parse_url($url, PHP_URL_HOST);

                return [
                    'title'       => $title ? html_entity_decode($title, ENT_QUOTES) : null,
                    'description' => $description ? html_entity_decode($description, ENT_QUOTES) : null,
                    'image'       => $this->resolveUrl($image, $url),
                    'domain'      => $domain,
                ];
            } catch (\Exception $e) {
                Log::warning('Link preview: excepción', ['url' => $url, 'error' => $e->getMessage()]);
                return null;
            }
        });

        if (!$data) {
            return response()->json(['error' => 'No se pudo obtener vista previa'], 500);
        }

        return response()->json($data);
    }

    private function getMetaTag(string $html, string $property): ?string
    {
        $prop = preg_quote($property, '/');

        // Cubre: comillas dobles y simples, property= y name=, en cualquier orden respecto a content=
        $patterns = [
            '/<meta[^>]+property=["\']' . $prop . '["\'][^>]+content=["\']([^"\']+)["\']/i',
            '/<meta[^>]+content=["\']([^"\']+)["\'][^>]+property=["\']' . $prop . '["\']/i',
            '/<meta[^>]+name=["\']' . $prop . '["\'][^>]+content=["\']([^"\']+)["\']/i',
            '/<meta[^>]+content=["\']([^"\']+)["\'][^>]+name=["\']' . $prop . '["\']/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $html, $matches)) {
                return $matches[1];
            }
        }

        return null;
    }

    private function getTitle(string $html): ?string
    {
        preg_match('/<title>([^<]+)<\/title>/i', $html, $matches);
        return $matches[1] ?? null;
    }

    /**
     * Convierte URLs de imagen relativas o protocol-relative en URLs absolutas,
     * usando como base el dominio de la página original.
     */
    private function resolveUrl(?string $imageUrl, string $baseUrl): ?string
    {
        if (!$imageUrl) {
            return null;
        }

        if (str_starts_with($imageUrl, 'http://') || str_starts_with($imageUrl, 'https://')) {
            return $imageUrl;
        }

        $parsedBase = parse_url($baseUrl);
        $scheme = $parsedBase['scheme'] ?? 'https';
        $host   = $parsedBase['host'] ?? '';

        if (str_starts_with($imageUrl, '//')) {
            return $scheme . ':' . $imageUrl;
        }

        if (str_starts_with($imageUrl, '/')) {
            return $scheme . '://' . $host . $imageUrl;
        }

        return $scheme . '://' . $host . '/' . $imageUrl;
    }
}