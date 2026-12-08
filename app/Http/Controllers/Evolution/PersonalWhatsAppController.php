<?php

namespace App\Http\Controllers\Evolution;

use App\Http\Controllers\Controller;
use App\Models\EvolutionSetting;
use App\Models\PersonalAccount;
use App\Models\User;
use App\Services\Evolution\EvolutionClient;
use App\Services\Evolution\EvolutionEvents;
use App\Services\Evolution\EvolutionException;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;

/**
 * «WhatsApp personal»: números vinculados por QR con Evolution API, para uso
 * interno (no para atender clientes ni automatizar). Todo aparte de la API oficial.
 */
class PersonalWhatsAppController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $settings = EvolutionSetting::current();

        return Inertia::render('PersonalWhatsApp/Index', [
            // El superadministrador ve también los números de los demás, pero solo
            // su estado (para desconectarlos o quitarlos): ni chats ni envíos.
            'accounts' => PersonalAccount::query()->when(! $user->isSuperAdmin(), fn ($q) => $q->visibleTo($user))->with(['owner:id,nombre', 'users:id,nombre'])->withCount([
                'chats',
                'messages as queued_count' => fn ($q) => $q->whereIn('status', ['queued', 'sending']),
                'messages as failed_today' => fn ($q) => $q->where('status', 'failed')->where('failed_at', '>=', now()->startOfDay()),
            ])->orderBy('id')->get()
                ->map(fn (PersonalAccount $a) => ($canUse = $a->canUse($user)) ? [
                    'id' => $a->id,
                    'name' => $a->name,
                    'status' => $a->status,
                    'status_label' => PersonalAccount::STATUSES[$a->status] ?? $a->status,
                    'phone' => $a->phone,
                    'profile_name' => $a->profile_name,
                    'owner' => $a->owner?->nombre,
                    'user_ids' => $a->users->pluck('id')->values(),
                    'users' => $a->users->pluck('nombre')->values(),
                    'min_delay_seconds' => $a->min_delay_seconds,
                    'max_delay_seconds' => $a->max_delay_seconds,
                    'daily_limit' => $a->daily_limit,
                    'last_connected_at' => $a->last_connected_at?->diffForHumans(),
                    'last_disconnected_at' => $a->last_disconnected_at?->diffForHumans(),
                    'disconnect_reason' => $a->disconnect_reason,
                    'last_error' => $a->last_error,
                    'last_webhook_at' => $a->last_webhook_at?->diffForHumans(),
                    'history_imported_at' => $a->history_imported_at?->diffForHumans(),
                    'can_manage' => $a->canManage($user),
                    'can_use' => true,
                    'can_remove' => $a->canRemove($user),
                    'chats_count' => $a->chats_count,
                    'queued_count' => $a->queued_count,
                    'failed_today' => $a->failed_today,
                    'sent_today' => $a->sentToday(),
                    'recent' => $a->messages()->with('chat:id,name,remote_jid,is_group')->latest('id')->limit(5)->get()->map(fn ($m) => [
                        'id' => $m->id,
                        'to' => $m->chat?->label() ?? '+'.preg_replace('/@.*$/', '', $m->remote_jid),
                        'type' => $m->type,
                        'body' => \Illuminate\Support\Str::limit((string) $m->body, 80),
                        'status' => $m->status,
                        'error' => $m->error,
                        'at' => $m->created_at?->format('d/m H:i'),
                    ])->values(),
                ] : [
                    'id' => $a->id,
                    'name' => $a->name,
                    'status' => $a->status,
                    'status_label' => PersonalAccount::STATUSES[$a->status] ?? $a->status,
                    'phone' => $a->phone,
                    'owner' => $a->owner?->nombre,
                    'users' => $a->users->pluck('nombre')->values(),
                    'can_manage' => false,
                    'can_use' => false,
                    'can_remove' => $a->canRemove($user),
                    'restricted' => true,
                    'recent' => [],
                ])->values(),
            'server' => $user->can('personal_whatsapp.manage') ? [
                'base_url' => $settings->base_url,
                'has_api_key' => filled($settings->api_key),
                'last_checked_at' => $settings->last_checked_at?->diffForHumans(),
                'last_error' => $settings->last_error,
            ] : null,
            'serverReady' => $settings->isConfigured(),
            'team' => User::where('activo', true)->where('id', '!=', $user->id)->orderBy('nombre')->get(['id', 'nombre']),
            'justCreated' => session('personal_account_created'),
        ]);
    }

    public function saveServer(Request $request)
    {
        $data = $request->validate([
            'base_url' => ['required', 'url:http,https', 'max:255'],
            'api_key' => ['nullable', 'string', 'max:255'],
        ], ['base_url.url' => 'Escribe la dirección completa, por ejemplo https://evolution.tudominio.com']);

        $settings = EvolutionSetting::current();
        $settings->base_url = rtrim($data['base_url'], '/');
        if (filled($data['api_key'] ?? null)) {
            $settings->api_key = $data['api_key'];
        }
        if (! filled($settings->api_key)) {
            return back()->withErrors(['api_key' => 'Pega la API key global de tu servidor Evolution.']);
        }
        $settings->save();
        Audit::log('personal_whatsapp.server_saved', $settings, ['base_url' => $settings->base_url]);

        try {
            $count = (new EvolutionClient($settings))->ping();
        } catch (EvolutionException $e) {
            $settings->update(['last_error' => mb_substr($e->getMessage(), 0, 500)]);

            return back()->with('error', 'Guardado, pero no conecta: '.$e->getMessage());
        }
        $settings->update(['last_checked_at' => now(), 'last_error' => null]);

        return back()->with('success', "Servidor Evolution conectado ({$count} instancias).");
    }

    public function store(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100'], 'accepted_risk' => ['accepted']], [
            'name.required' => 'Ponle un nombre al número (por ejemplo «Celular de ventas»).',
            'accepted_risk' => 'Confirma que leíste el aviso.',
        ]);
        if (! EvolutionSetting::current()->isConfigured()) {
            return back()->with('error', 'Primero hay que configurar el servidor Evolution.');
        }

        $account = PersonalAccount::create(['name' => trim($data['name']), 'user_id' => $request->user()->id]);

        try {
            $result = (new EvolutionClient)->createInstance($account, route('webhooks.evolution', $account->webhook_token));
        } catch (EvolutionException $e) {
            $account->delete();

            return back()->with('error', 'No se pudo crear la conexión: '.$e->getMessage());
        }

        $account->update(['instance_token' => $result['token']]);
        EvolutionEvents::storeQr($account, $result['qr']);
        Audit::log('personal_whatsapp.created', $account, ['name' => $account->name, 'accepted_risk' => true]);

        return back()->with('success', 'Escanea el QR desde el WhatsApp del teléfono.')->with('personal_account_created', $account->id);
    }

    /** Estado y QR vigente (la pantalla lo consulta cada pocos segundos mientras el QR está abierto). */
    public function qr(Request $request, PersonalAccount $account)
    {
        abort_unless($account->canManage($request->user()), 403);

        $qr = Cache::get(EvolutionEvents::qrKey($account));
        if (! $qr && ! $account->isConnected() && $account->status !== 'blocked') {
            try {
                $result = (new EvolutionClient)->connect($account);
                $qr = $result['qr'];
                EvolutionEvents::storeQr($account, $qr);
                if ($result['state'] === 'open') {
                    $account->update(['status' => 'connected', 'last_connected_at' => $account->last_connected_at ?? now(), 'disconnect_reason' => null]);
                } elseif ($qr && $account->status !== 'pending_qr') {
                    $account->update(['status' => 'pending_qr']);
                }
            } catch (EvolutionException $e) {
                return response()->json(['status' => $account->status, 'qr' => null, 'error' => $e->getMessage()]);
            }
        }

        $account->refresh();

        return response()->json([
            'status' => $account->status,
            'status_label' => PersonalAccount::STATUSES[$account->status] ?? $account->status,
            'phone' => $account->phone,
            'qr' => $account->isConnected() ? null : ($qr['base64'] ?? null),
            'pairing_code' => $account->isConnected() ? null : ($qr['pairingCode'] ?? null),
            'reason' => $account->disconnect_reason,
        ]);
    }

    /** Pregunta a Evolution el estado real (por si se perdió un aviso). */
    public function refresh(Request $request, PersonalAccount $account)
    {
        abort_unless($account->canUse($request->user()), 403);

        try {
            $state = (new EvolutionClient)->connectionState($account);
        } catch (EvolutionException $e) {
            $account->update(['last_error' => mb_substr($e->getMessage(), 0, 500)]);

            return back()->with('error', $e->getMessage());
        }

        // Mantiene al día los avisos que escucha la instancia (por ejemplo, estados de entrega).
        EvolutionEvents::syncWebhook($account);

        $status = match ($state) {
            'open' => 'connected',
            'connecting' => 'connecting',
            default => $account->status === 'blocked' ? 'blocked' : 'disconnected',
        };
        $account->update(['status' => $status, 'last_error' => null] + ($status === 'connected' && ! $account->last_connected_at ? ['last_connected_at' => now()] : []));

        return back()->with('success', "«{$account->name}»: ".PersonalAccount::STATUSES[$status].'.');
    }

    public function syncChats(Request $request, PersonalAccount $account, \App\Services\Evolution\PersonalChatSync $sync)
    {
        abort_unless($account->canUse($request->user()), 403);
        if (! $account->isConnected()) {
            return back()->with('error', 'Conecta el número antes de sincronizar.');
        }

        try {
            $result = $sync->sync($account);
        } catch (EvolutionException $e) {
            return back()->with('error', $e->getMessage());
        }

        // Además trae a la bandeja los chats recientes con sus últimos mensajes.
        EvolutionEvents::syncWebhook($account);
        \App\Jobs\ImportPersonalHistoryJob::dispatch($account->id);

        return back()->with('success', "Sincronizado: {$result['groups']} grupos y {$result['chats']} chats. Los chats recientes se están trayendo a la bandeja.");
    }

    /** Chats y grupos del número para elegir destino (búsqueda). */
    public function chats(Request $request, PersonalAccount $account)
    {
        abort_unless($account->canUse($request->user()), 403);
        $q = trim((string) $request->query('q', ''));

        return response()->json($account->chats()
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->where('name', 'like', "%{$q}%")->orWhere('remote_jid', 'like', "%{$q}%")))
            ->orderByDesc('is_group')->orderByDesc('last_activity_at')->orderBy('name')->limit(50)->get()
            ->map(fn ($c) => ['id' => $c->id, 'name' => $c->label(), 'is_group' => $c->is_group, 'jid' => $c->remote_jid]));
    }

    /** Mensaje de prueba: sale por la cola con pausa y «escribiendo…». */
    public function sendTest(Request $request, PersonalAccount $account, \App\Services\Evolution\PersonalSender $sender)
    {
        abort_unless($account->canUse($request->user()), 403);
        $data = $request->validate(['to' => ['required', 'string', 'max:128'], 'text' => ['required', 'string', 'max:4000']]);
        if (! $account->isConnected()) {
            return back()->with('error', 'El número no está conectado.');
        }

        try {
            $sender->queue($account, $data['to'], ['type' => 'text', 'text' => $data['text']], $request->user());
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['to' => $e->getMessage()]);
        }

        return back()->with('success', 'En cola: sale en unos segundos, con pausa y «escribiendo…».');
    }

    /** Números conectados que el usuario puede usar (para el modal de Reenviar). */
    public function available(Request $request)
    {
        return response()->json(PersonalAccount::visibleTo($request->user())->where('status', 'connected')->orderBy('name')->get()
            ->map(fn (PersonalAccount $a) => ['id' => $a->id, 'name' => $a->name, 'phone' => $a->phone, 'chats_count' => $a->chats()->count()]));
    }

    /**
     * Reenvío híbrido: un mensaje del chat oficial sale por un número personal
     * hacia chats, grupos o números escritos (de a uno, por la cola humana).
     */
    public function forward(Request $request, \App\Services\Evolution\PersonalSender $sender)
    {
        abort_unless($request->user()->can('chat'), 403);
        $data = $request->validate([
            'message_id' => ['required', 'integer', 'exists:messages,id'],
            'account_id' => ['required', 'integer'],
            'chat_ids' => ['array', 'max:5'],
            'chat_ids.*' => ['integer'],
            'numbers' => ['array', 'max:5'],
            'numbers.*' => ['string', 'max:32'],
        ]);
        $account = PersonalAccount::findOrFail($data['account_id']);
        abort_unless($account->canUse($request->user()), 403);
        if (! $account->isConnected()) {
            return response()->json(['message' => "«{$account->name}» no está conectado."], 422);
        }

        $chats = $account->chats()->whereIn('id', $data['chat_ids'] ?? [])->get();
        $numbers = collect($data['numbers'] ?? [])->map(fn ($n) => trim($n))->filter()->unique()->values();
        if ($chats->isEmpty() && $numbers->isEmpty()) {
            return response()->json(['message' => 'Elige al menos un chat, grupo o número.'], 422);
        }
        if ($chats->count() + $numbers->count() > 5) {
            return response()->json(['message' => 'Máximo 5 destinos por reenvío (protege el número contra bloqueos).'], 422);
        }

        $original = \App\Models\Message::with(['attachments', 'conversation'])->findOrFail($data['message_id']);
        $payload = \App\Http\Controllers\ChatController::forwardPayload($original);
        if (! $payload) {
            return response()->json(['message' => 'Este mensaje no se puede reenviar.'], 422);
        }
        $payload = [
            'type' => $payload['type'],
            'text' => $payload['type'] === 'text' ? $payload['text'] : ($payload['caption'] ?? null),
            'media_path' => $payload['media_path'] ?? null, // el mismo archivo, sin copia
            'mime_type' => $payload['mime_type'] ?? null,
            'filename' => $payload['filename'] ?? null,
            'source_message_id' => $original->id,
        ];

        $labels = [];
        try {
            foreach ($chats as $chat) {
                $sender->queue($account, $chat, $payload, $request->user());
                $labels[] = $chat->label();
            }
            foreach ($numbers as $number) {
                $sender->queue($account, $number, $payload, $request->user());
                $labels[] = '+'.\App\Services\Evolution\PersonalSender::normalizeNumber($number);
            }
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // Queda constancia en el chat oficial (nota interna, el cliente no la ve).
        if ($original->conversation?->contact_id) {
            \App\Models\ContactNote::create([
                'contact_id' => $original->conversation->contact_id,
                'user_id' => $request->user()->id,
                'body' => 'Reenviado por WhatsApp personal «'.$account->name.'» a: '.implode(', ', $labels).'.',
            ]);
        }
        Audit::log('personal_whatsapp.forward', $account, ['message_id' => $original->id, 'to' => $labels]);

        return response()->json(['queued' => count($labels), 'message' => 'En cola por «'.$account->name.'»: sale en unos segundos, de a uno.']);
    }

    public function update(Request $request, PersonalAccount $account)
    {
        abort_unless($account->canManage($request->user()), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'min_delay_seconds' => ['required', 'integer', 'min:2', 'max:60'],
            'max_delay_seconds' => ['required', 'integer', 'gte:min_delay_seconds', 'max:120'],
            'daily_limit' => ['required', 'integer', 'min:1', 'max:1000'],
            'user_ids' => ['array'],
            'user_ids.*' => ['integer', 'exists:users,id'],
        ], ['max_delay_seconds.gte' => 'La espera máxima no puede ser menor que la mínima.']);

        $account->update(collect($data)->except('user_ids')->all());
        $account->users()->sync(collect($data['user_ids'] ?? [])->reject(fn ($id) => (int) $id === $account->user_id)->values()->all());
        Audit::log('personal_whatsapp.updated', $account, collect($data)->except('user_ids')->all() + ['users' => $data['user_ids'] ?? []]);

        return back()->with('success', "«{$account->name}» guardado.");
    }

    public function logout(Request $request, PersonalAccount $account)
    {
        abort_unless($account->canRemove($request->user()), 403);

        try {
            (new EvolutionClient)->logout($account);
        } catch (EvolutionException $e) {
            if ($e->httpStatus !== 404 && $e->httpStatus !== 400) {
                return back()->with('error', $e->getMessage());
            }
        }
        EvolutionEvents::storeQr($account, null);
        $account->update(['status' => 'disconnected', 'last_disconnected_at' => now(), 'disconnect_reason' => 'Desconectado desde el panel.']);
        Audit::log('personal_whatsapp.logout', $account);

        return back()->with('success', "«{$account->name}» desconectado. Puedes vincularlo otra vez con un QR nuevo.");
    }

    public function destroy(Request $request, PersonalAccount $account)
    {
        abort_unless($account->canRemove($request->user()), 403);

        try {
            (new EvolutionClient)->deleteInstance($account);
        } catch (EvolutionException $e) {
            if ($e->httpStatus !== 404) {
                return back()->with('error', $e->getMessage());
            }
        }
        EvolutionEvents::storeQr($account, null);
        Audit::log('personal_whatsapp.deleted', $account, ['name' => $account->name, 'phone' => $account->phone]);
        $account->delete();

        return back()->with('success', 'Número quitado y sesión cerrada en el servidor Evolution.');
    }
}
