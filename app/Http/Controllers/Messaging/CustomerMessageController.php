<?php

namespace App\Http\Controllers\Messaging;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\CustomerMessageSetting;
use App\Models\Message;
use App\Models\Order;
use App\Models\WhatsAppTemplate;
use App\Services\Messaging\MessageVars;
use App\Services\Messaging\TemplateCatalog;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Throwable;

class CustomerMessageController extends Controller
{
    public function edit(TemplateCatalog $catalog)
    {
        $since = now()->subDays(30);
        $rated = Order::whereNotNull('rated_at')->where('rated_at', '>=', $since);

        return Inertia::render('CustomerMessages/Edit', [
            'events' => CustomerMessageSetting::current()->resolved(),
            'labels' => CustomerMessageSetting::EVENTS,
            'templates' => $catalog->options(),
            'templatesSyncedAt' => WhatsAppTemplate::max('synced_at') ? \Illuminate\Support\Carbon::parse(WhatsAppTemplate::max('synced_at'))->timezone('America/Lima')->format('d/m/Y H:i') : null,
            'orderVars' => MessageVars::ORDER,
            'contactVars' => MessageVars::CONTACT,
            'stats' => [
                'notices' => Message::where('origin', 'notice')->where('created_at', '>=', $since)->count(),
                'carts' => Conversation::where('cart_reminded_at', '>=', $since)->count(),
                'rating_avg' => round((float) (clone $rated)->avg('rating'), 1),
                'rating_count' => (clone $rated)->count(),
                'rating_low' => (clone $rated)->where('rating', '<=', 2)->count(),
                'opt_outs' => Contact::whereNotNull('marketing_opt_out_at')->count(),
            ],
            'recentRatings' => Order::whereNotNull('rated_at')->latest('rated_at')->limit(8)
                ->get(['id', 'conversation_id', 'client_name', 'rating', 'rated_at'])
                ->map(fn ($o) => [
                    'id' => $o->id,
                    'conversation_id' => $o->conversation_id,
                    'client' => $o->client_name ?: 'Cliente',
                    'rating' => $o->rating,
                    'at' => $o->rated_at->timezone('America/Lima')->format('d/m H:i'),
                ]),
        ]);
    }

    public function update(Request $request)
    {
        $keys = array_keys(CustomerMessageSetting::EVENTS);
        $rules = [];
        foreach ($keys as $key) {
            $rules += [
                "events.$key.enabled" => 'required|boolean',
                "events.$key.text" => 'nullable|string|max:1000',
                "events.$key.template.name" => 'nullable|string|max:255',
                "events.$key.template.language" => 'nullable|string|max:20',
                "events.$key.template.params" => 'nullable|array|max:10',
                "events.$key.template.params.*" => 'nullable|string|max:300',
                "events.$key.template.header_url" => 'nullable|url:https|max:1000',
            ];
        }
        $rules['events.cart_reminder.delay_hours'] = 'required|integer|min:1|max:23';
        $rules['events.survey.delay_minutes'] = 'required|integer|min:0|max:1440';

        $data = $request->validate($rules, [], ['events.cart_reminder.delay_hours' => 'horas de espera', 'events.survey.delay_minutes' => 'minutos de espera']);

        $events = [];
        $errors = [];
        foreach ($keys as $key) {
            $item = $data['events'][$key];
            $tpl = $item['template'] ?? [];
            $tpl['params'] = array_values(array_map(fn ($p) => (string) $p, $tpl['params'] ?? []));
            $tpl['language'] = filled($tpl['name'] ?? null) ? ($tpl['language'] ?: 'es') : null;
            $item['template'] = $tpl;

            if ($item['enabled'] && blank($item['text'] ?? null) && blank($tpl['name'] ?? null)) {
                $errors["events.$key.text"] = 'Escribe el mensaje o elige una plantilla.';
            }
            if ($item['enabled'] && filled($tpl['name'] ?? null)) {
                $template = WhatsAppTemplate::findByKey($tpl['name'], $tpl['language']);
                if (WhatsAppTemplate::exists() && ($problem = TemplateCatalog::problem($template, $tpl['params'], $tpl['header_url'] ?? null))) {
                    $errors["events.$key.template.name"] = $problem;
                }
            }
            $events[$key] = $item;
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $settings = CustomerMessageSetting::current();
        $settings->update(['events' => $events]);
        Audit::log('customer_messages.updated', $settings, ['enabled' => collect($events)->map(fn ($e) => $e['enabled'])->all()]);

        return back()->with('success', 'Avisos guardados.');
    }

    public function syncTemplates(TemplateCatalog $catalog)
    {
        try {
            $r = $catalog->sync();
        } catch (Throwable $e) {
            return back()->with('error', 'No se pudo leer las plantillas de Meta: '.$e->getMessage());
        }

        return back()->with('success', "Plantillas actualizadas: {$r['approved']} aprobadas de {$r['total']}.");
    }
}
