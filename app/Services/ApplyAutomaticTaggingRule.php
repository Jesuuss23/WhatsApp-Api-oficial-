<?php

namespace App\Services;

use App\Models\TagRule;
use Illuminate\Support\Str;

class ApplyAutomaticTaggingRule
{
    /**
     * Evalúa el texto del mensaje contra todas las palabras clave activas.
     * Aplica la regla global de "el más largo gana".
     */
    public function apply(string $text, string $direction): ?int
    {
        // 1. Obtener todas las reglas aplicables con sus palabras clave
        $rules = TagRule::where('activo', true)
            ->where(function ($query) use ($direction) {
                $query->where('disparador', $direction)
                      ->orWhere('disparador', 'both');
            })
            ->with('keywords')
            ->get();

        // 2. Extraer y agrupar TODAS las palabras clave en una sola lista global
        $allKeywords = collect();
        foreach ($rules as $rule) {
            foreach ($rule->keywords as $keyword) {
                // Adjuntamos el tag_id temporalmente para saber a quién le pertenece
                $keyword->associated_tag_id = $rule->tag_id;
                $allKeywords->push($keyword);
            }
        }

        // 3. ¡AQUÍ ESTÁ LA MAGIA! Ordenamos globalmente: la frase más larga de todo el sistema va primero
        $sortedKeywords = $allKeywords->sortByDesc(function ($keyword) {
            return mb_strlen($keyword->palabra_clave);
        });

        // 4. Normalizar el texto del mensaje una sola vez fuera de los bucles
        $normalizedText = Str::lower(trim($text));

        // 5. Evaluar en orden de prioridad estricto
        foreach ($sortedKeywords as $keyword) {
            $normalizedKeyword = Str::lower(trim($keyword->palabra_clave));

            if ($keyword->tipo_coincidencia === 'exact') {
                if ($normalizedText === $normalizedKeyword) {
                    return $keyword->associated_tag_id; // Match exacto global
                }
            } else { // 'contains'
                if (str_contains($normalizedText, $normalizedKeyword)) {
                    return $keyword->associated_tag_id; // El "contiene" más largo gana
                }
            }
        }

        return null;
    }
}