<?php

namespace App\Http\Controllers;

use App\Models\MessageAttachment;
use App\Models\FavoriteSticker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class MediaController extends Controller
{
    /**
     * Obtiene archivos del servidor para la galería.
     */
    public function gallery(Request $request)
    {
        $type = $request->query('type', 'image');
        $search = $request->query('search');

        $query = MessageAttachment::whereHas('message', function ($q) use ($type) {
            $q->whereIn('tipo', ['image', 'video', 'sticker']);
            if ($type !== 'all') {
                $q->where('tipo', $type);
            }
        });

        if ($search) {
            $query->where('ruta_archivo', 'like', "%{$search}%");
        }

        $files = $query->with('message')
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(function ($attachment) {
                return [
                    'id'   => $attachment->id,
                    'tipo' => $attachment->message->tipo ?? 'image',
                    'url'  => asset('storage/' . $attachment->ruta_archivo),
                    'ruta' => $attachment->ruta_archivo,
                ];
            });

        return response()->json($files);
    }

    /**
     * Sube un archivo y devuelve la URL pública.
     */
    public function upload(Request $request)
    {
        $request->validate([
            'file' => 'required|file|'.\App\Support\Uploads::MIMES.'|max:16384', // 16MB máximo
        ]);

        $file = $request->file('file');
        $mimeType = $file->getMimeType();
        
        // Determinar carpeta según tipo
        if (str_starts_with($mimeType, 'image/')) {
            $folder = 'uploads/images';
        } elseif (str_starts_with($mimeType, 'video/')) {
            $folder = 'uploads/videos';
        } elseif (str_starts_with($mimeType, 'audio/')) {
            $folder = 'uploads/audios';
        } else {
            $folder = 'uploads/documents';
        }

        $path = $file->store($folder, 'public');
        
        return response()->json([
            'url'  => asset('storage/' . $path),
            'ruta' => $path,
            'tipo' => $mimeType,
        ]);
    }

    /**
     * Marcar/desmarcar sticker como favorito.
     */
    public function toggleFavorite(Request $request)
    {
        $request->validate([
            'ruta_archivo' => 'required|string',
            'nombre'       => 'nullable|string|max:100',
        ]);

        $favorite = FavoriteSticker::where('user_id', auth()->id())
            ->where('ruta_archivo', $request->ruta_archivo)
            ->first();

        if ($favorite) {
            $favorite->delete();
            return response()->json(['status' => 'removed']);
        }

        FavoriteSticker::create([
            'user_id'      => auth()->id(),
            'ruta_archivo' => $request->ruta_archivo,
            'nombre'       => $request->nombre,
        ]);

        return response()->json(['status' => 'added']);
    }

    /**
     * Obtener stickers favoritos del usuario.
     */
    public function favorites()
    {
        $stickers = FavoriteSticker::where('user_id', auth()->id())
            ->orderByDesc('created_at')
            ->get()
            ->map(function ($sticker) {
                return [
                    'id'    => $sticker->id,
                    'url'   => asset('storage/' . $sticker->ruta_archivo),
                    'ruta'  => $sticker->ruta_archivo,
                    'nombre'=> $sticker->nombre,
                ];
            });

        return response()->json($stickers);
    }
}