<?php

namespace App\Services\Catalog;

use App\Http\Controllers\ProductController;
use App\Models\AiSetting;
use App\Models\Product;
use App\Models\ProductImport;
use App\Services\Ai\AiBudget;
use App\Services\Ai\AiEngine;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;

/**
 * Importar productos desde Excel (o CSV):
 *
 * 1. Se lee el archivo y se busca la fila de títulos.
 * 2. Se proponen las columnas de cada campo: primero por el nombre del título y,
 *    si hay IA configurada, la IA revisa títulos y unas filas de ejemplo, y
 *    traduce las unidades y estados que no se reconocen («Kilos», «Und.», «Sí»).
 * 3. Cada fila se revisa: nueva, actualiza un SKU existente o tiene errores.
 * 4. Solo se guardan las filas que el usuario deja marcadas.
 */
class ProductImporter
{
    public const FIELDS = [
        'sku' => 'Código SKU',
        'categoria' => 'Categoría',
        'nombre' => 'Producto',
        'presentacion' => 'Peso / Presentación',
        'unidad_medida' => 'Unidad de medida',
        'precio' => 'Precio (S/)',
        'descripcion' => 'Descripción',
        'estado' => 'Estado',
    ];

    public const MAX_ROWS = 2000;

    public const MAX_COLUMNS = 40;

    /** Títulos habituales de cada campo (sin tildes y en minúsculas). */
    private const SYNONYMS = [
        'sku' => ['sku', 'codigo sku', 'cod sku', 'codigo', 'cod', 'cod.', 'code', 'referencia', 'ref', 'codigo de producto', 'cod producto', 'item'],
        'categoria' => ['categoria', 'category', 'rubro', 'familia', 'linea', 'seccion', 'grupo'],
        'nombre' => ['producto', 'nombre', 'nombre del producto', 'nombre producto', 'articulo', 'product', 'name'],
        'presentacion' => ['peso / presentacion', 'peso/presentacion', 'presentacion', 'peso', 'contenido', 'tamano', 'formato'],
        'unidad_medida' => ['unidad de medida', 'unidad', 'u.m.', 'um', 'u/m', 'medida', 'unit', 'uom'],
        'precio' => ['precio (s/)', 'precio s/', 'precio', 'pvp', 'precio venta', 'precio de venta', 'price', 'valor', 'importe'],
        'descripcion' => ['descripcion', 'detalle', 'detalles', 'observaciones', 'notas', 'description'],
        'estado' => ['estado', 'status', 'situacion', 'disponible', 'activo'],
    ];

    private const UNIT_WORDS = [
        'kg' => ['kg', 'kgs', 'kilo', 'kilos', 'kilogramo', 'kilogramos', 'k'],
        'g' => ['g', 'gr', 'grs', 'gramo', 'gramos'],
        'unidad' => ['unidad', 'unidades', 'und', 'und.', 'unid', 'u', 'un', 'pza', 'pieza', 'piezas', 'uni'],
        'paquete' => ['paquete', 'paquetes', 'paq', 'paq.', 'pqt', 'pack', 'bolsa'],
        'caja' => ['caja', 'cajas', 'cj', 'cja', 'box'],
        'litro' => ['litro', 'litros', 'l', 'lt', 'lts', 'ltr'],
    ];

    private const STATE_WORDS = [
        'activo' => ['activo', 'activa', 'si', 'sí', '1', 'true', 'disponible', 'a', 'habilitado', 'en venta', 'yes'],
        'inactivo' => ['inactivo', 'inactiva', 'no', '0', 'false', 'baja', 'deshabilitado', 'descontinuado', 'oculto'],
        'agotado' => ['agotado', 'agotada', 'sin stock', 'sin existencias', 'no hay'],
    ];

    public function __construct(private AiEngine $ai) {}

    // ------------------------------------------------------------------
    // 1. Leer el archivo
    // ------------------------------------------------------------------

    /** @return array{headers: list<string>, rows: list<array{n: int, cells: list<string>}>} */
    public function read(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $type = ['xlsx' => 'Xlsx', 'xls' => 'Xls', 'csv' => 'Csv', 'txt' => 'Csv', 'ods' => 'Ods'][$extension] ?? null;
        if (! $type) {
            throw new InvalidArgumentException('Sube un archivo de Excel (.xlsx o .xls), .ods o .csv.');
        }

        $reader = IOFactory::createReader($type);
        if ($reader instanceof Csv) {
            $reader->setInputEncoding(Csv::GUESS_ENCODING);
        }
        $reader->setReadDataOnly(true);

        try {
            $book = $reader->load($file->getRealPath());
        } catch (\Throwable) {
            throw new InvalidArgumentException('No se pudo leer el archivo. Ábrelo en Excel, guárdalo como .xlsx y vuelve a subirlo.');
        }

        // La primera hoja con datos.
        $grid = [];
        foreach ($book->getAllSheets() as $sheet) {
            $grid = $sheet->toArray(null, true, false, false);
            if (collect($grid)->contains(fn ($row) => collect($row)->filter(fn ($v) => self::cell($v) !== '')->isNotEmpty())) {
                break;
            }
        }

        return self::table($grid);
    }

    /** Busca la fila de títulos (la primera con dos o más celdas entre las 15 primeras) y las filas de datos. */
    public static function table(array $grid): array
    {
        $headerAt = null;
        foreach (array_slice($grid, 0, 15, true) as $i => $row) {
            if (collect($row)->filter(fn ($v) => self::cell($v) !== '')->count() >= 2) {
                $headerAt = $i;
                break;
            }
        }
        if ($headerAt === null) {
            throw new InvalidArgumentException('No se encontró la fila de títulos. La primera fila debe tener los nombres de las columnas (SKU, Producto, Precio…).');
        }

        $headers = array_map(fn ($v) => mb_substr(self::cell($v), 0, 80), array_slice(array_values($grid[$headerAt]), 0, self::MAX_COLUMNS));
        // Quita columnas vacías del final.
        while ($headers !== [] && end($headers) === '') {
            array_pop($headers);
        }
        $width = count($headers);

        $rows = [];
        foreach ($grid as $i => $row) {
            if ($i <= $headerAt) {
                continue;
            }
            $cells = array_map(fn ($v) => mb_substr(self::cell($v), 0, 2000), array_slice(array_pad(array_values($row), $width, null), 0, $width));
            if (implode('', $cells) === '') {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                throw new InvalidArgumentException('El archivo tiene más de '.self::MAX_ROWS.' productos. Divídelo en partes.');
            }
            $rows[] = ['n' => $i + 1, 'cells' => $cells];
        }
        if ($rows === []) {
            throw new InvalidArgumentException('El archivo no tiene productos debajo de los títulos.');
        }

        return ['headers' => $headers, 'rows' => $rows];
    }

    private static function cell(mixed $value): string
    {
        if (is_float($value)) {
            // 12.0 → «12»; 12.5 → «12.5»
            return rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
        }

        return trim(preg_replace('/\s+/u', ' ', (string) $value));
    }

    // ------------------------------------------------------------------
    // 2. Proponer columnas (títulos + IA)
    // ------------------------------------------------------------------

    /** @return array<string, ?int> campo → índice de columna */
    public static function guessMapping(array $headers): array
    {
        $normalized = array_map(fn ($h) => self::norm($h), $headers);
        $mapping = array_fill_keys(array_keys(self::FIELDS), null);
        $used = [];

        // Primero coincidencias exactas; después, títulos que contienen la palabra.
        foreach (['exact', 'contains'] as $pass) {
            foreach (self::SYNONYMS as $field => $words) {
                if ($mapping[$field] !== null) {
                    continue;
                }
                foreach ($words as $word) {
                    foreach ($normalized as $i => $header) {
                        if (isset($used[$i]) || $header === '') {
                            continue;
                        }
                        $hit = $pass === 'exact' ? $header === $word : (mb_strlen($word) > 3 && str_contains($header, $word));
                        if ($hit) {
                            $mapping[$field] = $i;
                            $used[$i] = true;
                            continue 3;
                        }
                    }
                }
            }
        }

        return $mapping;
    }

    /**
     * Le pide a la IA las columnas y la traducción de unidades y estados.
     *
     * @return array{mapping: array<string, ?int>, values: array, ai: array}
     */
    public function suggest(array $headers, array $rows): array
    {
        $mapping = self::guessMapping($headers);
        $values = ['unidades' => [], 'estados' => []];
        $settings = AiSetting::current();

        if (blank($settings->resolvedApiKey()) || AiBudget::isPaused($settings)) {
            return ['mapping' => $mapping, 'values' => $values, 'ai' => ['used' => false, 'reason' => 'La IA no está configurada o llegó a su límite de gasto: las columnas se eligieron por sus títulos.']];
        }

        try {
            $answer = $this->ai->complete($settings, self::SYSTEM_PROMPT, self::prompt($headers, $rows));
            $data = self::json($answer);
        } catch (\Throwable $e) {
            report($e);

            return ['mapping' => $mapping, 'values' => $values, 'ai' => ['used' => false, 'reason' => 'La IA no respondió: las columnas se eligieron por sus títulos.']];
        }

        $suggested = [];
        foreach (self::FIELDS as $field => $label) {
            $index = $data['columnas'][$field] ?? null;
            if (is_int($index) && $index >= 0 && $index < count($headers) && ! in_array($index, $suggested, true)) {
                $suggested[$field] = $index;
            } elseif ($index === null && array_key_exists($field, $data['columnas'] ?? [])) {
                $suggested[$field] = null;
            }
        }
        // Una columna va a un solo campo: manda la propuesta de la IA y los títulos completan lo que falte.
        $merged = $suggested;
        $used = array_flip(array_filter($suggested, fn ($i) => $i !== null));
        foreach ($mapping as $field => $index) {
            if (! array_key_exists($field, $merged)) {
                $merged[$field] = $index !== null && ! isset($used[$index]) ? $index : null;
            }
        }
        $mapping = array_merge(array_fill_keys(array_keys(self::FIELDS), null), $merged);

        foreach ((array) ($data['unidades'] ?? []) as $raw => $unit) {
            if (is_string($unit) && isset(Product::UNITS[$unit])) {
                $values['unidades'][self::norm((string) $raw)] = $unit;
            }
        }
        foreach ((array) ($data['estados'] ?? []) as $raw => $state) {
            if (is_string($state) && isset(Product::STATES[$state])) {
                $values['estados'][self::norm((string) $raw)] = $state;
            }
        }

        return ['mapping' => $mapping, 'values' => $values, 'ai' => [
            'used' => true,
            'columns' => array_keys($suggested),
            'notes' => is_string($data['notas'] ?? null) ? mb_substr($data['notas'], 0, 500) : null,
        ]];
    }

    private const SYSTEM_PROMPT = <<<'TXT'
Ayudas a importar un catálogo de productos de un negocio peruano desde Excel.
Recibes los títulos de las columnas (con su número), filas de ejemplo y los valores distintos de algunas columnas.
Responde SOLO con un objeto JSON, sin texto antes ni después, con esta forma:
{"columnas": {"sku": n|null, "categoria": n|null, "nombre": n|null, "presentacion": n|null, "unidad_medida": n|null, "precio": n|null, "descripcion": n|null, "estado": n|null},
 "unidades": {"valor tal cual": "kg|g|unidad|paquete|caja|litro"},
 "estados": {"valor tal cual": "activo|inactivo|agotado"},
 "notas": "una frase opcional con advertencias"}
Reglas:
- sku: código interno del producto. nombre: el nombre del producto. presentacion: peso, tamaño o contenido (ej. «1 kg», «x 6»).
- unidad_medida: cómo se vende (por kilo, unidad, paquete…). precio: precio de venta en soles (no el costo).
- Usa null si no hay columna para ese campo. Una columna va a un solo campo.
- En «unidades» y «estados» traduce solo los valores que aparecen en las columnas elegidas.
TXT;

    private static function prompt(array $headers, array $rows): string
    {
        $titles = collect($headers)->map(fn ($h, $i) => "{$i}: ".($h === '' ? '(sin título)' : $h))->implode("\n");
        $sample = collect($rows)->take(10)->map(fn ($r) => json_encode($r['cells'], JSON_UNESCAPED_UNICODE))->implode("\n");
        $distinct = collect($headers)->keys()->mapWithKeys(function ($i) use ($rows) {
            $values = collect($rows)->pluck("cells.$i")->filter(fn ($v) => $v !== '')->unique()->values();

            return $values->count() <= 25 && $values->count() > 0 ? [$i => $values->all()] : [];
        })->map(fn ($v, $i) => "{$i}: ".json_encode($v, JSON_UNESCAPED_UNICODE))->implode("\n");

        return "Títulos:\n{$titles}\n\nFilas de ejemplo:\n{$sample}\n\nValores distintos por columna:\n".($distinct ?: '(ninguna columna con pocos valores)');
    }

    private static function json(string $text): array
    {
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        $data = $start !== false && $end !== false ? json_decode(substr($text, $start, $end - $start + 1), true) : null;
        if (! is_array($data) || ! is_array($data['columnas'] ?? null)) {
            throw new \RuntimeException('Respuesta de la IA sin el formato esperado.');
        }

        return $data;
    }

    // ------------------------------------------------------------------
    // 3. Revisar filas
    // ------------------------------------------------------------------

    /**
     * @param  array{unidad_medida?: string, estado?: string, update_existing?: bool}  $options
     * @return list<array{index: int, n: int, action: string, data: array, errors: list<string>}>
     */
    public function evaluate(ProductImport $import, array $mapping, array $options = []): array
    {
        $defaultUnit = isset(Product::UNITS[$options['unidad_medida'] ?? '']) ? $options['unidad_medida'] : null;
        $defaultState = isset(Product::STATES[$options['estado'] ?? '']) ? $options['estado'] : 'activo';
        $update = (bool) ($options['update_existing'] ?? true);
        $values = $import->values ?? [];

        $rows = $import->rows;
        $skus = collect($rows)->map(fn ($r) => ProductController::cleanSku(self::pick($r['cells'], $mapping, 'sku')))->filter()->unique()->values();
        $existing = Product::whereIn('sku', $skus)->get(['id', 'sku', 'nombre', 'precio', 'catalog_source_id'])->keyBy('sku');

        $seen = [];
        $result = [];
        foreach ($rows as $index => $row) {
            $cells = $row['cells'];
            $errors = [];

            $sku = ProductController::cleanSku(self::pick($cells, $mapping, 'sku'));
            $name = self::pick($cells, $mapping, 'nombre');
            $priceRaw = self::pick($cells, $mapping, 'precio');
            $price = $priceRaw === null ? null : CatalogSyncService::number($priceRaw);
            $unitRaw = self::pick($cells, $mapping, 'unidad_medida');
            $unit = $unitRaw === null ? $defaultUnit : self::unit($unitRaw, $values['unidades'] ?? []);
            $stateRaw = self::pick($cells, $mapping, 'estado');
            $state = $stateRaw === null ? $defaultState : self::state($stateRaw, $values['estados'] ?? []);

            if (! $sku) {
                $errors[] = 'Falta el código SKU.';
            } elseif (mb_strlen($sku) > 64) {
                $errors[] = 'El SKU tiene más de 64 caracteres.';
            } elseif (isset($seen[$sku])) {
                $errors[] = "SKU repetido en el archivo (fila {$seen[$sku]}).";
            }
            if (! $name) {
                $errors[] = 'Falta el nombre del producto.';
            }
            if ($price === null || $price < 0 || $price > 99999999) {
                $errors[] = $priceRaw === null ? 'Falta el precio.' : "Precio «{$priceRaw}» no válido.";
            }
            if (! $unit) {
                $errors[] = $unitRaw === null ? 'Falta la unidad de medida.' : "Unidad «{$unitRaw}» no reconocida.";
            }
            if (! $state) {
                $errors[] = "Estado «{$stateRaw}» no reconocido.";
            }

            $match = $sku ? $existing->get($sku) : null;
            if ($match?->catalog_source_id) {
                $errors[] = 'Ese SKU es de un producto del catálogo externo: se cambia allá.';
            }
            if ($sku && ! isset($seen[$sku])) {
                $seen[$sku] = $row['n'];
            }

            $action = $errors ? 'error' : ($match ? ($update ? 'update' : 'skip') : 'create');
            $result[] = [
                'index' => $index,
                'n' => $row['n'],
                'action' => $action,
                'data' => [
                    'sku' => $sku,
                    'categoria' => self::limit(self::pick($cells, $mapping, 'categoria'), 100),
                    'nombre' => self::limit($name, 255),
                    'presentacion' => self::limit(self::pick($cells, $mapping, 'presentacion'), 60),
                    'unidad_medida' => $unit,
                    'precio' => $price === null ? null : round($price, 2),
                    'descripcion' => self::limit(self::pick($cells, $mapping, 'descripcion'), 5000),
                    'estado' => $state,
                ],
                'current' => $match ? ['nombre' => $match->nombre, 'precio' => (float) $match->precio] : null,
                'errors' => $errors,
            ];
        }

        return $result;
    }

    private static function pick(array $cells, array $mapping, string $field): ?string
    {
        $index = $mapping[$field] ?? null;
        if (! is_int($index) || ! array_key_exists($index, $cells)) {
            return null;
        }
        $value = trim((string) $cells[$index]);

        return $value === '' ? null : $value;
    }

    private static function limit(?string $value, int $max): ?string
    {
        return $value === null ? null : mb_substr($value, 0, $max);
    }

    public static function unit(string $raw, array $aiValues = []): ?string
    {
        $key = self::norm($raw);
        foreach (self::UNIT_WORDS as $unit => $words) {
            if (in_array($key, $words, true) || in_array(rtrim($key, '.'), $words, true)) {
                return $unit;
            }
        }

        return $aiValues[$key] ?? null;
    }

    public static function state(string $raw, array $aiValues = []): ?string
    {
        $key = self::norm($raw);
        foreach (self::STATE_WORDS as $state => $words) {
            if (in_array($key, $words, true)) {
                return $state;
            }
        }

        return $aiValues[$key] ?? null;
    }

    private static function norm(string $value): string
    {
        return trim(preg_replace('/\s+/', ' ', Str::lower(Str::ascii($value))));
    }

    // ------------------------------------------------------------------
    // 4. Guardar lo elegido
    // ------------------------------------------------------------------

    /**
     * @param  list<int>  $selected  índices de las filas marcadas
     * @return array{created: int, updated: int, skipped: int, rejected: list<array>}
     */
    public function apply(ProductImport $import, array $selected, array $options = []): array
    {
        $rows = $this->evaluate($import, $import->mapping ?? [], $options);
        $selected = array_flip($selected);
        $report = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'rejected' => []];

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::transaction(function () use ($chunk, $selected, &$report) {
                foreach ($chunk as $row) {
                    if (! isset($selected[$row['index']])) {
                        $report['skipped']++;

                        continue;
                    }
                    if ($row['action'] === 'error') {
                        $report['rejected'][] = ['fila' => $row['n'], 'sku' => $row['data']['sku'], 'nombre' => $row['data']['nombre'], 'motivo' => implode(' ', $row['errors'])];

                        continue;
                    }
                    if ($row['action'] === 'skip') {
                        $report['skipped']++;

                        continue;
                    }

                    $data = $row['data'];
                    $product = Product::where('sku', $data['sku'])->lockForUpdate()->first();
                    if ($product?->catalog_source_id) {
                        $report['rejected'][] = ['fila' => $row['n'], 'sku' => $data['sku'], 'nombre' => $data['nombre'], 'motivo' => 'Ese SKU es de un producto del catálogo externo.'];

                        continue;
                    }
                    if ($product) {
                        // Al actualizar, una celda vacía no borra lo que ya tenía el producto.
                        $product->update(array_filter($data, fn ($v) => $v !== null));
                        $report['updated']++;
                    } else {
                        Product::create($data);
                        $report['created']++;
                    }
                }
            });
        }

        return $report;
    }
}
