<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Exports\ContactsExport;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Inertia\Inertia;
use App\Models\Tag;

class ExportController extends Controller
{
    public function index()
    {
        $tags = Tag::orderBy('nombre')->get();
        return Inertia::render('Admin/Exports/Index', [
            'tags' => $tags,
        ]);
    }

    public function download(Request $request)
    {
        $filters = [
            'tag_ids'              => $request->query('tag_ids', []),
            'desde'                => $request->query('desde'),
            'hasta'                => $request->query('hasta'),
            'estado_conversacion'  => $request->query('estado_conversacion'),
        ];

        \App\Support\Audit::log('contacts.exported', null, $filters);

        return Excel::download(new ContactsExport($filters), 'contactos.xlsx');
    }
}