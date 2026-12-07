<?php

namespace App\Http\Controllers;

use App\Jobs\ImportProductsJob;
use App\Models\Product;
use App\Models\ProductImport;
use App\Services\Catalog\ProductImporter;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use InvalidArgumentException;

/**
 * Importar productos desde Excel: subir, revisar columnas y filas, confirmar
 * y ver el resultado (con las filas rechazadas y el motivo).
 */
class ProductImportController extends Controller
{
    public function __construct(private ProductImporter $importer) {}

    public function index()
    {
        return Inertia::render('Products/Import', [
            'fields' => collect(ProductImporter::FIELDS)->map(fn ($label, $value) => compact('value', 'label'))->values(),
            'units' => collect(Product::UNITS)->map(fn ($label, $value) => compact('value', 'label'))->values(),
            'states' => collect(Product::STATES)->map(fn ($label, $value) => compact('value', 'label'))->values(),
            'recent' => ProductImport::with('user:id,nombre')->latest('id')->limit(5)->get(['id', 'user_id', 'filename', 'status', 'report', 'created_at', 'finished_at']),
        ]);
    }

    /** Lee el archivo y propone columnas (por títulos y con la IA). */
    public function analyze(Request $request)
    {
        $request->validate([
            'file' => ['required', 'file', 'max:5120', 'mimes:xlsx,xls,csv,txt,ods'],
        ], ['file.mimes' => 'Sube un archivo de Excel (.xlsx o .xls), .ods o .csv.', 'file.max' => 'El archivo pesa más de 5 MB.']);

        try {
            $table = $this->importer->read($request->file('file'));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $suggestion = $this->importer->suggest($table['headers'], $table['rows']);
        $import = ProductImport::create([
            'user_id' => $request->user()->id,
            'filename' => mb_substr($request->file('file')->getClientOriginalName(), 0, 255),
            'headers' => $table['headers'],
            'rows' => $table['rows'],
            'mapping' => $suggestion['mapping'],
            'values' => $suggestion['values'],
            'ai' => $suggestion['ai'],
        ]);

        return response()->json($this->present($import, $suggestion['mapping'], []));
    }

    /** Vuelve a revisar las filas con las columnas y opciones que eligió el usuario. */
    public function preview(Request $request, ProductImport $import)
    {
        abort_unless($import->status === 'draft', 409, 'Esta importación ya se confirmó.');
        [$mapping, $options] = $this->choices($request, $import);
        $import->update(['mapping' => $mapping]);

        return response()->json($this->present($import, $mapping, $options));
    }

    /** Guarda en segundo plano las filas marcadas. */
    public function confirm(Request $request, ProductImport $import)
    {
        abort_unless($import->status === 'draft', 409, 'Esta importación ya se confirmó.');
        [$mapping, $options] = $this->choices($request, $import);
        $selected = $request->validate([
            'selected' => ['required', 'array', 'min:1', 'max:'.ProductImporter::MAX_ROWS],
            'selected.*' => ['integer', 'min:0'],
        ], ['selected.required' => 'Marca al menos un producto para importar.'])['selected'];

        $import->update(['mapping' => $mapping, 'status' => 'queued']);
        ImportProductsJob::dispatch($import->id, array_values(array_unique($selected)), $options);

        return response()->json(['id' => $import->id, 'status' => $import->fresh()->status]);
    }

    public function show(ProductImport $import)
    {
        return response()->json($import->only(['id', 'filename', 'status', 'report', 'finished_at']));
    }

    private function choices(Request $request, ProductImport $import): array
    {
        $columns = count($import->headers);
        $data = $request->validate([
            'mapping' => ['required', 'array'],
            'mapping.*' => ['nullable', 'integer', 'min:0', 'max:'.($columns - 1)],
            'unidad_medida' => ['nullable', Rule::in(array_keys(Product::UNITS))],
            'estado' => ['nullable', Rule::in(array_keys(Product::STATES))],
            'update_existing' => ['boolean'],
        ]);

        $mapping = [];
        foreach (array_keys(ProductImporter::FIELDS) as $field) {
            $value = $data['mapping'][$field] ?? null;
            $mapping[$field] = $value === null ? null : (int) $value;
        }
        $used = array_filter($mapping, fn ($v) => $v !== null);
        if (count($used) !== count(array_unique($used))) {
            abort(response()->json(['message' => 'Una columna no puede ir a dos campos.'], 422));
        }

        return [$mapping, [
            'unidad_medida' => $data['unidad_medida'] ?? null,
            'estado' => $data['estado'] ?? 'activo',
            'update_existing' => (bool) ($data['update_existing'] ?? true),
        ]];
    }

    private function present(ProductImport $import, array $mapping, array $options): array
    {
        $rows = $this->importer->evaluate($import, $mapping, $options);

        return [
            'id' => $import->id,
            'filename' => $import->filename,
            'headers' => $import->headers,
            'mapping' => $mapping,
            'ai' => $import->ai,
            'rows' => $rows,
            'totals' => collect($rows)->countBy('action')->all() + ['all' => count($rows)],
        ];
    }
}
