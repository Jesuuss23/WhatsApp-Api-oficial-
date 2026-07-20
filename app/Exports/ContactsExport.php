<?php

namespace App\Exports;

use App\Models\Contact;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

class ContactsExport implements FromCollection, WithHeadings, WithMapping
{
    protected array $filters;

    public function __construct(array $filters)
    {
        $this->filters = $filters;
    }

    public function collection()
    {
        $query = Contact::query()->with('tags');

        // Filtrar por etiquetas
        if (!empty($this->filters['tag_ids'])) {
            $query->whereHas('tags', function ($q) {
                $q->whereIn('tags.id', $this->filters['tag_ids']);
            });
        }

        // Filtrar por fecha de último mensaje (desde/hasta)
        if (!empty($this->filters['desde'])) {
            $query->whereHas('messages', fn($q) => $q->where('created_at', '>=', $this->filters['desde']));
        }
        if (!empty($this->filters['hasta'])) {
            $query->whereHas('messages', fn($q) => $q->where('created_at', '<=', $this->filters['hasta']));
        }

        // Filtrar por estado de conversación
        if (!empty($this->filters['estado_conversacion'])) {
            $query->whereHas('conversations', fn($q) => $q->where('estado', $this->filters['estado_conversacion']));
        }

        return $query->get();
    }

    public function headings(): array
    {
        return [
            'ID',
            'Número WhatsApp',
            'Nombre WhatsApp',
            'Nombre personalizado',
            'Etiquetas',
            'Mensajes sin leer',
            'Intervenido',
            'Creado el',
        ];
    }

    public function map($contact): array
    {
        return [
            $contact->id,
            $contact->whatsapp_id,
            $contact->nombre_whatsapp,
            $contact->nombre_personalizado,
            $contact->tags->pluck('nombre')->implode(', '),
            $contact->contador_sin_leer,
            $contact->esta_intervenido ? 'Sí' : 'No',
            $contact->created_at->format('d/m/Y H:i'),
        ];
    }
}