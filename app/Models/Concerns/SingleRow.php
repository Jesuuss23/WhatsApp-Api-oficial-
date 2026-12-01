<?php

namespace App\Models\Concerns;

/**
 * Tablas de configuración con una sola fila. No se asume id = 1: en MySQL el
 * id lo da el autoincremento (y no se reinicia), así que se toma la primera
 * fila y solo se crea si no hay ninguna.
 */
trait SingleRow
{
    protected static function singleRow(array $defaults = []): static
    {
        $row = static::query()->orderBy('id')->first();
        if ($row) {
            return $row;
        }

        $row = new static;
        $row->forceFill($defaults)->save();

        // Recién creada: se recargan los valores por defecto de la base de datos.
        return $row->fresh();
    }
}
