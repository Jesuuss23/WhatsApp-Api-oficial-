<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\QuickReply;
use App\Models\QuickReplyCategory;
use App\Models\ArchivoComando;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use App\Models\LinkComando;                   
use App\Services\LinkPreviewService;            

class QuickReplyController extends Controller
{
    public function index()
    {
        $categorias = QuickReplyCategory::withCount('quickReplies')->orderBy('nombre')->get();
        $comandos = QuickReply::with(['category', 'archivo'])->orderBy('atajo')->get();
        $archivos = ArchivoComando::orderBy('created_at', 'desc')->get();
        $links = LinkComando::orderBy('created_at', 'desc')->get();

        return Inertia::render('Admin/QuickReplies/Index', [
            'categorias' => $categorias,
            'comandos'   => $comandos,
            'archivos'   => $archivos,
            'links'      => $links,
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
            'tipo' => 'required|in:texto,imagen,documento,link',
            'link_id' => 'nullable|exists:links_comandos,id',
            'category_id' => 'nullable|exists:quick_reply_categories,id',
            'archivo_id'  => 'nullable|exists:archivos_comandos,id',
        ]);

        QuickReply::create($request->all());
        return back()->with('success', 'Comando creado');
    }

    public function update(Request $request, $id)
    {
        $comando = QuickReply::findOrFail($id);
        $comando->update($request->only('atajo', 'titulo', 'mensaje', 'tipo', 'category_id', 'archivo_id', 'link_id'));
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
            'file'        => 'required|file|'.\App\Support\Uploads::MIMES.'|max:16384',
            'tipo_archivo' => 'required|in:imagen,documento',
        ]);

        $file = $request->file('file');
        $path = \App\Support\MediaStore::putUpload($file, \App\Support\MediaStore::APP, 'quick-replies');
        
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
        $archivo->delete();
        \App\Support\MediaStore::release($archivo->ruta_archivo);
        return back()->with('success', 'Archivo eliminado');
    }

    public function listarParaChat()
    {
        $comandos = QuickReply::with(['category', 'archivo', 'link'])
            ->where('activo', true)
            ->orderBy('atajo')
            ->get()
            ->groupBy(function ($comando) {
                return $comando->category ? $comando->category->nombre : 'Sin categoría';
            });

        $result = [];
        foreach ($comandos as $categoria => $items) {
            $cat = $items->first()->category;
            $result[$categoria] = [
                'icono' => $cat->icono ?? null,
                'comandos' => $items->map(function ($cmd) {
                    return [
                        'id'      => $cmd->id,
                        'atajo'   => $cmd->atajo,
                        'tipo'    => $cmd->tipo,
                        'titulo'  => $cmd->titulo,
                        'mensaje' => $cmd->mensaje,
                    ];
                })->values(),
            ];
        }

        return response()->json($result);
    }

    public function storeLink(Request $request, LinkPreviewService $linkPreviewService)
    {
        $request->validate([
            'url' => 'required|url|max:2048',
        ]);

        $preview = $linkPreviewService->fetch($request->url, useCache: false); // fresco, no cacheado

        LinkComando::create([
            'url'         => $request->url,
            'titulo'      => $preview['title'] ?? parse_url($request->url, PHP_URL_HOST),
            'descripcion' => $preview['description'] ?? null,
            'imagen'      => $preview['image'] ?? null,
            'domain'      => $preview['domain'] ?? parse_url($request->url, PHP_URL_HOST),
        ]);

        return back()->with('success', 'Link agregado');
    }
    public function destroyLink($id)
    {
        LinkComando::destroy($id);
        return back()->with('success', 'Link eliminado');
    }
}