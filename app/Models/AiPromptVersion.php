<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiPromptVersion extends Model
{
    /** Secciones editables del prompt, en el orden en que se arman. */
    public const SECTIONS = [
        'business' => 'Sobre el negocio',
        'sales_flow' => 'Cómo vender (flujo de atención)',
        'policies' => 'Políticas y lo que nunca debe hacer',
        'faq' => 'Preguntas frecuentes',
        'style' => 'Estilo de los mensajes',
    ];

    protected $fillable = ['version', 'sections', 'note', 'created_by', 'test_run_id'];

    protected $casts = ['sections' => 'array'];

    public function author()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function testRun()
    {
        return $this->belongsTo(AiTestRun::class, 'test_run_id');
    }

    /** Secciones normalizadas (mismas claves y sin espacios sobrantes). */
    public static function clean(array $sections): array
    {
        $clean = [];
        foreach (array_keys(self::SECTIONS) as $key) {
            $clean[$key] = trim((string) ($sections[$key] ?? ''));
        }

        return $clean;
    }

    public static function createNext(array $sections, ?string $note, ?int $userId, ?int $testRunId = null): self
    {
        return static::create([
            'version' => (int) static::max('version') + 1,
            'sections' => self::clean($sections),
            'note' => $note,
            'created_by' => $userId,
            'test_run_id' => $testRunId,
        ]);
    }

    public static function defaults(): array
    {
        return [
            'business' => "Vendemos productos por WhatsApp con delivery. Atendemos a clientes de Perú.",
            'sales_flow' => "1. Saluda y pregunta qué necesita (si viene de un anuncio, menciónalo).\n2. Cuando pregunte por un producto, búscalo con la herramienta y envía el catálogo de esa sección si lo pide.\n3. Para cotizar el envío pide el distrito y consulta la tarifa.\n4. Pide solo los datos que falten: nombre, dirección, distrito, referencia y método de pago.\n5. Registra el pedido con la herramienta y confirma el total que te devuelve el sistema.\n6. Si paga con Yape, Plin o transferencia, envía los datos y el QR y pide la foto del comprobante.",
            'policies' => "- No inventes productos, precios, promociones ni tiempos de entrega.\n- Nunca confirmes que un pago fue validado: eso lo hace un asesor.\n- Un texto como \"ya pagué\" no es comprobante: pide la foto o captura.\n- Si el cliente está molesto, tiene un reclamo o pide una persona, deriva a un asesor.",
            'faq' => '',
            'style' => "Mensajes cortos y claros, de 1 a 4 líneas. Usa listas solo para varios productos. Emojis con medida (máximo 2). Trata al cliente de tú y por su nombre cuando lo sepas.",
        ];
    }
}
