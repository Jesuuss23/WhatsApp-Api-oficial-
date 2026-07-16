<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\QuickReply;
use App\Models\QuickReplyCategory;
use App\Models\ArchivoComando;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class QuickReplyController extends Controller
{
    public function index()
    {
        $categorias = QuickReplyCategory::withCount('quickReplies')->orderBy('nombre')->get();
        $comandos = QuickReply::with(['category', 'archivo'])->orderBy('atajo')->get();
        $archivos = ArchivoComando::orderBy('created_at', 'desc')->get();

        return Inertia::render('Admin/QuickReplies/Index', [
            'categorias' => $categorias,
            'comandos'   => $comandos,
            'archivos'   => $archivos,
        ]);
    }

    public function storeCategory(Request $request)
    {
        $request->validate(['nombre' => 'required|string|max:100', 'icono' => 'nullable|string|max:10']);
        QuickReplyCategory::create($request->only('nombre', 'icono'));
        return back()->with('success', 'Categoría creada');
    }

    public function updateCategory(Request $request, $id)
    {
        $categoria = QuickReplyCategory::findOrFail($id);
        $categoria->update($request->only('nombre', 'icono'));
        return back()->with('success', 'Categoría actualizada');
    }

    public function destroyCategory($id)
    {
        QuickReplyCategory::destroy($id);
        return back()->with('success', 'Categoría eliminada');
    }

    public function store(Request $request)
    {
        $request->validate([
            'atajo'       => 'required|string|max:50|unique:quick_replies,atajo',
            'titulo'      => 'nullable|string|max:150',
            'mensaje'     => 'required|string',
            'tipo'        => 'required|in:texto,imagen,documento',
            'category_id' => 'nullable|exists:quick_reply_categories,id',
            'archivo_id'  => 'nullable|exists:archivos_comandos,id',
        ]);

        QuickReply::create($request->all());
        return back()->with('success', 'Comando creado');
    }

    public function update(Request $request, $id)
    {
        $comando = QuickReply::findOrFail($id);
        $comando->update($request->only('atajo', 'titulo', 'mensaje', 'tipo', 'category_id', 'archivo_id'));
        return back()->with('success', 'Comando actualizado');
    }

    public function destroy($id)
    {
        QuickReply::destroy($id);
        return back()->with('success', 'Comando eliminado');
    }

    public function uploadFile(Request $request)
    {
        $request->validate([
            'file'        => 'required|file|max:16384',
            'tipo_archivo' => 'required|in:imagen,documento',
        ]);

        $file = $request->file('file');
        $path = $file->store('archivos_comandos', 'public');
        
        ArchivoComando::create([
            'nombre_original' => $file->getClientOriginalName(),
            'ruta_archivo'    => $path,
            'mime_type'       => $file->getMimeType(),
            'tamano_bytes'    => $file->getSize(),
            'tipo_archivo'    => $request->tipo_archivo,
        ]);

        return back()->with('success', 'Archivo subido');
    }

    public function destroyFile($id)
    {
        $archivo = ArchivoComando::findOrFail($id);
        Storage::disk('public')->delete($archivo->ruta_archivo);
        $archivo->delete();
        return back()->with('success', 'Archivo eliminado');
    }

    public function listarParaChat()
    {
        $comandos = QuickReply::with(['category', 'archivo'])
            ->where('activo', true)
            ->orderBy('atajo')
            ->get()
            ->groupBy(function ($comando) {
                return $comando->category ? $comando->category->nombre : 'Sin categoría';
            });

        return response()->json($comandos);
    }
}