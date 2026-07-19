<?php

namespace App\Services;

use App\Models\LinkPreview;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class LinkPreviewService
{
    /**
     * Obtiene la vista previa de un enlace.
     * Si ya está en BD y es reciente (menos de 24h), la devuelve de inmediato.
     * Si no, la obtiene mediante scraping/API externa, la guarda y la devuelve.
     *
     * @param string $url
     * @return array|null
     */
    public function fetch(string $url): ?array
    {
        // 1. Buscar en caché local
        $urlHash = hash('sha256', $url);
        $cached = LinkPreview::where('url_hash', $urlHash)->first();

        if ($cached && $cached->processed_at && $cached->processed_at->diffInHours(now()) < 24) {
            // Retornar datos cacheados
            return [
                'title'       => $cached->title,
                'description' => $cached->description,
                'image'       => $cached->image,
                'domain'      => $cached->domain,
            ];
        }

        // 2. Obtener datos frescos
        $data = $this->scrape($url);

        if ($data) {
            // Guardar o actualizar en caché local
            LinkPreview::updateOrCreate(
                ['url_hash' => $urlHash],
                [
                    'url'         => $url,
                    'title'       => $data['title'],
                    'description' => $data['description'],
                    'image'       => $data['image'],
                    'domain'      => $data['domain'],
                    'processed_at'=> now(),
                ]
            );
        }

        return $data;
    }

    /**
     * Realiza el scraping o utiliza APIs externas según el dominio.
     */
    protected function scrape(string $url): ?array
    {
        $domain = parse_url($url, PHP_URL_HOST);

        // 1. YouTube se queda igual porque oEmbed es oficial, gratis y nativo
        if (str_contains($domain, 'youtube.com') || str_contains($domain, 'youtu.be')) {
            return $this->scrapeYouTube($url, $domain);
        }

        // 2. Quitamos el "if" de Google Maps. 
        // Ahora tanto Spotify, Google Maps, Facebook, etc., van directo a tu API de LinkPreview:
        return $this->scrapeGeneric($url, $domain);
    }

    protected function scrapeYouTube(string $url, string $domain): ?array
    {
        try {
            $response = Http::timeout(4)->get('https://www.youtube.com/oembed', [
                'url'    => $url,
                'format' => 'json'
            ]);

            if ($response->successful()) {
                $data = $response->json();
                return [
                    'title'       => $data['title'] ?? 'Video de YouTube',
                    'description' => 'Presiona para reproducir el video de ' . ($data['author_name'] ?? 'YouTube') . '.',
                    'image'       => $data['thumbnail_url'] ?? null,
                    'domain'      => $domain,
                ];
            }
        } catch (\Exception $e) {
            Log::warning('YouTube oEmbed falló', ['error' => $e->getMessage()]);
        }
        return $this->scrapeGeneric($url, $domain);
    }

    protected function scrapeGoogleMaps(string $url, string $domain): ?array
        {
            // Si es un link corto de la aplicación de mapas, intentamos resolver la redirección primero
            if (str_contains($domain, 'goo.gl')) {
                try {
                    $response = Http::timeout(3)->withHeaders([
                        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)'
                    ])->head($url);
                    $url = $response->handler()->getInternalResponse()->getEffectiveUrl() ?? $url;
                    $domain = parse_url($url, PHP_URL_HOST);
                } catch (\Exception $e) {}
            }

            preg_match('/@(-?\d+\.\d+),(-?\d+\.\d+)/', $url, $matches);
            $lat = $matches[1] ?? null;
            $lng = $matches[2] ?? null;

            if ($lat && $lng) {
                // Usamos un mapa estático libre de OpenStreetMap/Wikimedia para evitar bloqueos por cookies
                $staticMap = "https://maps.wikimedia.org/osm-intl/15/{$lat}/{$lng}/600x300.png";
                return [
                    'title'       => 'Ubicación Compartida',
                    'description' => "Coordenadas: Latitud {$lat}, Longitud {$lng}. Presiona para abrir la ruta en Google Maps.",
                    'image'       => $staticMap,
                    'domain'      => $domain,
                ];
            }

            return [
                'title'       => 'Google Maps',
                'description' => 'Ubicación seleccionada en el mapa. Haz clic para ver los detalles de navegación.',
                'image'       => 'https://maps.gstatic.com/tactile/wm/2e/maps_sf_wb_512.png',
                'domain'      => $domain,
            ];
        }

protected function scrapeGeneric(string $url, string $domain): ?array
    {
        try {
            $apiKey = env('LINKPREVIEW_API_KEY');

            $response = Http::timeout(5)->get('https://api.linkpreview.net', [
                'key' => $apiKey,
                'q'   => $url
            ]);

            if ($response->successful()) {
                $res = $response->json();
                
                // 1. FILTRO CRÍTICO: Si el título viene vacío, o es igual a la URL original, ponemos un texto limpio
                $title = !empty($res['title']) && $res['title'] !== $url ? $res['title'] : 'Visitar Sitio Web';
                
                // 2. FILTRO CRÍTICO: Si la descripción repite el link o viene vacía, la limpiamos
                $description = !empty($res['description']) && $res['description'] !== $url 
                    ? $res['description'] 
                    : 'Haz clic en el enlace para ver los detalles del sitio.';

                return [
                    'title'       => html_entity_decode($title, ENT_QUOTES),
                    'description' => html_entity_decode($description, ENT_QUOTES),
                    'image'       => !empty($res['image']) ? $res['image'] : null,
                    'domain'      => $domain,
                ];
            }
        } catch (\Exception $e) {
            Log::error('Fallo al consultar LinkPreview API', ['error' => $e->getMessage()]);
        }

        return $this->fallback($url, $domain);
    }

    /**
     * Fallback limpio de emergencia para que nunca se duplique el texto
     */
    protected function fallback(string $url, string $domain): array
    {
        return [
            'title'       => 'Enlace Web', // Título genérico limpio en lugar de la URL suelta
            'description' => 'Presiona para visitar este sitio web de forma externa.',
            'image'       => null,
            'domain'      => $domain,
        ];
    }

    protected function getMetaTag(string $html, string $property): ?string
    {
        $prop = preg_quote($property, '/');
        $patterns = [
            '/<meta[^>]+property=["\']' . $prop . '["\'][^>]+content=["\']([^"\']+)["\']/i',
            '/<meta[^>]+content=["\']([^"\']+)["\'][^>]+property=["\']' . $prop . '["\']/i',
            '/<meta[^>]+name=["\']' . $prop . '["\'][^>]+content=["\']([^"\']+)["\']/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $html, $matches)) {
                return $matches[1];
            }
        }
        return null;
    }

    protected function getTitle(string $html): ?string
    {
        preg_match('/<title>([^<]+)<\/title>/i', $html, $matches);
        return $matches[1] ?? null;
    }

    protected function resolveUrl(?string $imageUrl, string $baseUrl): ?string
    {
        if (!$imageUrl) return null;
        if (str_starts_with($imageUrl, 'http://') || str_starts_with($imageUrl, 'https://')) {
            return $imageUrl;
        }
        $parsedBase = parse_url($baseUrl);
        $scheme = $parsedBase['scheme'] ?? 'https';
        $host   = $parsedBase['host'] ?? '';

        if (str_starts_with($imageUrl, '//')) return $scheme . ':' . $imageUrl;
        if (str_starts_with($imageUrl, '/')) return $scheme . '://' . $host . $imageUrl;
        return $scheme . '://' . $host . '/' . $imageUrl;
    }
}