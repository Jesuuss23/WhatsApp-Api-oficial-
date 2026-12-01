<?php

namespace App\Services\Catalog;

use App\Models\InfoSource;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Consulta una fuente de información para la IA, con caché y un texto
 * recortado para no gastar tokens de más.
 */
class InfoSourceService
{
    /** @return array{name: string, content: mixed, cached: bool} */
    public function fetch(InfoSource $source, ?string $query = null, bool $useCache = true): array
    {
        $query = trim((string) $query);
        if ($source->needs_query && $query === '') {
            throw new RuntimeException("La fuente «{$source->name}» necesita un dato para consultar (por ejemplo, el número de pedido).");
        }
        $query = Str::limit($query, 100, '');

        $url = $this->buildUrl($source->url, $query);
        $key = 'info-source:'.$source->id.':'.sha1($url);

        if ($useCache && $source->cache_minutes > 0 && ($hit = Cache::get($key)) !== null) {
            return ['name' => $source->name, 'content' => $hit, 'cached' => true];
        }

        try {
            $request = RemoteJson::request($source->auth_type, $source->auth_header, $source->auth_secret, (int) config('catalog.info.timeout'));
            $content = $this->compact(RemoteJson::get($request, $url, 2 * 1024 * 1024)['json'], $source->max_chars);
        } catch (RuntimeException $e) {
            $source->forceFill(['last_error' => $e->getMessage(), 'last_used_at' => now()])->save();
            throw $e;
        }

        $source->forceFill(['last_error' => null, 'last_used_at' => now()])->save();
        if ($useCache && $source->cache_minutes > 0) {
            Cache::put($key, $content, now()->addMinutes($source->cache_minutes));
        }

        return ['name' => $source->name, 'content' => $content, 'cached' => false];
    }

    /** {consulta} se reemplaza codificado; si no está en la URL va como ?q=. */
    public function buildUrl(string $template, string $query): string
    {
        if (str_contains($template, '{consulta}')) {
            return str_replace('{consulta}', rawurlencode($query), $template);
        }
        if ($query === '') {
            return $template;
        }

        return $template.(str_contains($template, '?') ? '&' : '?').'q='.rawurlencode($query);
    }

    /** Devuelve el JSON tal cual si cabe; si no, lo recorta como texto. */
    private function compact(mixed $json, int $maxChars): mixed
    {
        $maxChars = max(200, min($maxChars, 20000));
        $text = is_string($json) ? $json : json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return mb_strlen($text) <= $maxChars ? $json : mb_substr($text, 0, $maxChars).' …(recortado)';
    }
}
