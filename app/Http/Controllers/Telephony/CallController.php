<?php

namespace App\Http\Controllers\Telephony;

use App\Http\Controllers\Controller;
use App\Models\Call;
use App\Models\Conversation;
use App\Models\TelephonyNumber;
use App\Models\TelephonySetting;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;

/** Página «Llamadas»: historial, filtros y métricas del mes. */
class CallController extends Controller
{
    public function index(Request $request)
    {
        $settings = TelephonySetting::current();
        if (! $settings->is_enabled) {
            return $request->user()->can('telephony.manage')
                ? redirect()->route('settings.telephony.edit')->with('error', 'Activa la telefonía para ver las llamadas.')
                : abort(404);
        }

        $filters = $request->validate([
            'outcome' => ['nullable', 'in:all,'.implode(',', array_keys(Call::OUTCOMES))],
            'number' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:40'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $outcome = $filters['outcome'] ?? 'all';

        $calls = Call::with(['contact:id,whatsapp_id,nombre_whatsapp,nombre_personalizado', 'number:id,phone_number,friendly_name', 'user:id,nombre'])
            ->when($outcome !== 'all', fn ($q) => $q->where('outcome', $outcome))
            ->when($filters['number'] ?? null, fn ($q, $id) => $q->where('telephony_number_id', $id))
            ->when($filters['q'] ?? null, function ($q, $term) {
                $digits = preg_replace('/\D+/', '', $term);
                $q->where(function ($w) use ($term, $digits) {
                    if ($digits !== '') {
                        $w->where('from', 'like', "%{$digits}%")->orWhere('to', 'like', "%{$digits}%");
                    }
                    $w->orWhereHas('contact', fn ($c) => $c->where('nombre_personalizado', 'like', "%{$term}%")->orWhere('nombre_whatsapp', 'like', "%{$term}%"));
                });
            })
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->where('started_at', '>=', Carbon::parse($d, 'America/Lima')->startOfDay()->utc()))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->where('started_at', '<=', Carbon::parse($d, 'America/Lima')->endOfDay()->utc()))
            ->latest('started_at')->latest('id')
            ->paginate(30)
            ->withQueryString();

        $chats = $this->chatsFor($request, $calls->getCollection()->pluck('contact_id')->filter()->unique()->all());

        $user = $request->user();
        $calls->through(fn (Call $c) => [
            'id' => $c->id,
            'started_at' => $c->started_at?->timezone('America/Lima')->format('d/m/Y H:i'),
            'day' => $c->started_at?->timezone('America/Lima')->isToday() ? 'Hoy' : $c->started_at?->timezone('America/Lima')->format('d/m'),
            'time' => $c->started_at?->timezone('America/Lima')->format('H:i'),
            'direction' => $c->direction,
            'customer' => $c->customerNumber(),
            'contact_name' => $c->contact ? ($c->contact->nombre_personalizado ?: $c->contact->nombre_whatsapp) : null,
            'contact_id' => $c->contact_id,
            'conversation_id' => $chats[$c->contact_id] ?? null,
            'line' => $c->number ? ($c->number->friendly_name ?: $c->number->phone_number) : $c->to,
            'outcome' => $c->outcome,
            'status' => $c->status,
            'duration' => $c->duration,
            'talk_seconds' => $c->talk_seconds,
            'answered_by' => $c->answered_by ?: $c->user?->nombre,
            'price' => $c->price,
            'price_unit' => $c->price_unit,
            'city' => $c->caller_city,
            'voicemail' => $c->voicemail_path ? \App\Support\MediaStore::url($c->voicemail_path) : null,
            'voicemail_pending' => $c->voicemail_url && ! $c->voicemail_path,
            'voicemail_duration' => $c->voicemail_duration,
            // Grabación de la llamada (y su transcripción): solo para quien puede escucharla.
            // El mensaje de voz lo escucha todo el equipo, para devolver la llamada.
            ...(($c->recording_url || $c->recording_path) && ! $c->recordingVisibleTo($user)
                ? ['recording' => null, 'recording_pending' => false, 'recording_duration' => null, 'transcript' => null, 'summary' => null, 'recording_hidden' => true]
                : [
                    'recording' => $c->recording_path ? \App\Support\MediaStore::url($c->recording_path) : null,
                    'recording_pending' => $c->recording_url && ! $c->recording_path,
                    'recording_duration' => $c->recording_duration,
                    'transcript' => $c->transcript,
                    'summary' => $c->summary,
                    'recording_hidden' => false,
                ]),
        ]);

        return Inertia::render('Calls/Index', [
            'calls' => $calls,
            'filters' => ['outcome' => $outcome] + array_filter($filters),
            'outcomes' => Call::OUTCOMES,
            'numbers' => TelephonyNumber::orderBy('phone_number')->get(['id', 'phone_number', 'friendly_name']),
            'stats' => $this->stats(),
            'canManage' => $request->user()->can('telephony.manage'),
        ]);
    }

    private function stats(): array
    {
        $today = now('America/Lima')->startOfDay()->utc();
        $month = now('America/Lima')->startOfMonth()->utc();
        $monthCalls = Call::where('started_at', '>=', $month);
        $answered = (clone $monthCalls)->where('outcome', 'answered');

        return [
            'today' => Call::where('started_at', '>=', $today)->count(),
            'missed_today' => Call::where('started_at', '>=', $today)->whereIn('outcome', ['missed', 'voicemail'])->count(),
            'voicemail_today' => Call::where('started_at', '>=', $today)->where('outcome', 'voicemail')->count(),
            'month' => (clone $monthCalls)->count(),
            'answer_rate' => ($total = (clone $monthCalls)->where('outcome', '!=', 'in_progress')->count())
                ? (int) round((clone $answered)->count() * 100 / $total) : null,
            'avg_talk' => (int) round((float) (clone $answered)->avg('talk_seconds')),
            'cost_month' => round((float) (clone $monthCalls)->sum('price'), 2),
            'currency' => (clone $monthCalls)->whereNotNull('price_unit')->value('price_unit') ?: 'USD',
            'provider_name' => \App\Services\Telephony\TelephonyProviders::NAMES[TelephonySetting::current()->provider] ?? 'Twilio',
            'live' => Call::where('outcome', 'in_progress')->where('started_at', '>=', now()->subHours(2))->count(),
        ];
    }

    /**
     * Chat oficial más reciente de cada contacto que el usuario puede ver
     * (nunca uno de un número personal ajeno).
     *
     * @return array<int, int>
     */
    private function chatsFor(Request $request, array $contactIds): array
    {
        if (! $contactIds || ! $request->user()->can('chat')) {
            return [];
        }

        return Conversation::visibleTo($request->user())
            ->whereIn('contact_id', $contactIds)
            ->whereNull('personal_account_id')
            ->orderBy('id')
            ->pluck('id', 'contact_id')
            ->all();
    }
}
