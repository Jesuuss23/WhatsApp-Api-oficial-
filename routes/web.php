<?php

use App\Http\Controllers\Admin\ExportController;
use App\Http\Controllers\Admin\QuickReplyController;
use App\Http\Controllers\Admin\TagRuleController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\AiAlertController;
use App\Http\Controllers\Alerts\AlertSettingsController;
use App\Http\Controllers\Alerts\NotificationController;
use App\Http\Controllers\Alerts\PushSubscriptionController;
use App\Http\Controllers\AiPromptController;
use App\Http\Controllers\AiSettingController;
use App\Http\Controllers\AudioController;
use App\Http\Controllers\Catalog\CatalogSourceController;
use App\Http\Controllers\Catalog\CatalogWebhookController;
use App\Http\Controllers\Catalog\InfoSourceController;
use App\Http\Controllers\Flows\FlowController;
use App\Http\Controllers\Flows\FlowRunController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\DeliveryController;
use App\Http\Controllers\DeliveryDispatchController;
use App\Http\Controllers\FileManagerController;
use App\Http\Controllers\IaSectionController;
use App\Http\Controllers\InternalChatController;
use App\Http\Controllers\LinkPreviewController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\TagController;
use App\Http\Controllers\TemplateController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WhatsAppController;
use App\Http\Controllers\WhatsAppSettingsController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Payments\CulqiSettingsController;
use App\Http\Controllers\Payments\CulqiWebhookController;
use App\Http\Controllers\Payments\PayController;
use App\Http\Controllers\Payments\PaymentController;
use Inertia\Inertia;

/*
|--------------------------------------------------------------------------
| Webhooks externos (sin sesión, autenticados por firma)
|--------------------------------------------------------------------------
*/
Route::middleware('throttle:webhooks')->group(function () {
    Route::get('/webhook/whatsapp', [WhatsAppController::class, 'verifyWebhook']);
    Route::post('/webhook/whatsapp', [WhatsAppController::class, 'receiveMessage'])
        ->middleware('meta.signature');
    // Messenger e Instagram: mismo secreto y mismo procesamiento en cola.
    Route::get('/webhook/meta', [WhatsAppController::class, 'verifyWebhook']);
    Route::post('/webhook/meta', [WhatsAppController::class, 'receiveMessage'])->middleware('meta.signature')->name('webhooks.meta');
    Route::post('/webhook/culqi/{token}', CulqiWebhookController::class)->name('webhooks.culqi');
    Route::post('/webhook/catalog/{source}', CatalogWebhookController::class)->name('webhooks.catalog');
    // WhatsApp personal por QR (Evolution API): URL secreta por número, aparte de Meta.
    Route::post('/webhook/evolution/{token}', \App\Http\Controllers\Evolution\EvolutionWebhookController::class)->name('webhooks.evolution');
    // Telefonía (Twilio): URL secreta + firma X-Twilio-Signature con el token del cliente.
    Route::post('/webhook/voice/{token}', [\App\Http\Controllers\Telephony\VoiceWebhookController::class, 'incoming'])->name('webhooks.voice');
    Route::post('/webhook/voice/{token}/dial', [\App\Http\Controllers\Telephony\VoiceWebhookController::class, 'dial'])->name('webhooks.voice.dial');
    Route::post('/webhook/voice/{token}/bridge', [\App\Http\Controllers\Telephony\VoiceWebhookController::class, 'bridge'])->name('webhooks.voice.bridge');
    Route::post('/webhook/voice/{token}/queue', [\App\Http\Controllers\Telephony\VoiceWebhookController::class, 'queue'])->name('webhooks.voice.queue');
    Route::post('/webhook/voice/{token}/voicemail', [\App\Http\Controllers\Telephony\VoiceWebhookController::class, 'voicemail'])->name('webhooks.voice.voicemail');
    Route::post('/webhook/voice/{token}/recording', [\App\Http\Controllers\Telephony\VoiceWebhookController::class, 'recording'])->name('webhooks.voice.recording');
    Route::post('/webhook/voice/{token}/status', [\App\Http\Controllers\Telephony\VoiceWebhookController::class, 'status'])->name('webhooks.voice.status');
    Route::post('/webhook/orders', \App\Http\Controllers\Orders\OrderStatusWebhookController::class)->name('webhooks.orders');
});

/*
|--------------------------------------------------------------------------
| Página pública de pago (link personal por pedido)
|--------------------------------------------------------------------------
*/
Route::prefix('pagar/{token}')->name('pay.')->middleware('throttle:30,1')->group(function () {
    Route::get('/', [PayController::class, 'show'])->name('show');
    Route::post('/preparar', [PayController::class, 'prepare'])->name('prepare');
    Route::post('/cobrar', [PayController::class, 'charge'])->middleware('throttle:6,1')->name('charge');
    Route::post('/verificar', [PayController::class, 'check'])->name('check');
});

// Seguimiento del pedido para el cliente (enlace privado que vence).
Route::get('/seguimiento/{token}', [\App\Http\Controllers\TrackingController::class, 'show'])
    ->middleware('throttle:30,1')->where('token', '[A-Za-z0-9]{40}')->name('tracking.show');

/*
|--------------------------------------------------------------------------
| Panel
|--------------------------------------------------------------------------
*/
Route::redirect('/', '/dashboard');

Route::middleware('auth')->group(function () {
    // Archivo en un bucket privado: redirige a un enlace firmado nuevo.
    Route::get('/media/f/{mediaFile}', [MediaController::class, 'file'])->middleware('throttle:600,1')->name('media.file');

    Route::get('/dashboard', \App\Http\Controllers\DashboardController::class)->name('dashboard');
    Route::get('/dashboard/ai-spend', [\App\Http\Controllers\DashboardController::class, 'aiSpendJson'])->name('dashboard.ai-spend');

    // Perfil (todos los usuarios)
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile/devices/{device}', [\App\Http\Controllers\Auth\DeviceController::class, 'destroy'])->name('profile.devices.destroy');
    Route::delete('/profile/devices', [\App\Http\Controllers\Auth\DeviceController::class, 'destroyOthers'])->name('profile.devices.destroy-others');
    Route::delete('/profile/devices/{device}/trust', [\App\Http\Controllers\Auth\DeviceController::class, 'untrust'])->name('profile.devices.untrust');
    Route::delete('/profile/google', [ProfileController::class, 'unlinkGoogle'])->name('profile.google.unlink');
    Route::put('/profile/backup-email', [\App\Http\Controllers\Auth\BackupEmailController::class, 'update'])->middleware('throttle:6,1')->name('profile.backup-email');
    Route::post('/profile/passkeys/confirm-password', [\App\Http\Controllers\Auth\PasskeyController::class, 'confirmPassword'])->middleware('throttle:6,1')->name('profile.passkeys.confirm-password');
    Route::delete('/profile/passkeys/{passkey}', [\App\Http\Controllers\Auth\PasskeyController::class, 'destroy'])->middleware('throttle:6,1')->name('profile.passkeys.destroy');
    Route::put('/profile/allowed-ips', [\App\Http\Controllers\Auth\DeviceController::class, 'updateAllowedIps'])->middleware('throttle:6,1')->name('profile.allowed-ips');

    // Chat interno del equipo (todos los usuarios)
    Route::get('/internal-chat', [InternalChatController::class, 'index'])->name('internal-chat.index');
    Route::get('/internal-chat/{id}', [InternalChatController::class, 'show'])->name('internal-chat.show');
    Route::post('/internal/conversations', [InternalChatController::class, 'storeConversation'])->name('internal.conversations.store');
    Route::post('/internal/conversations/{conversation}/messages', [InternalChatController::class, 'store'])->name('internal.messages.store');
    Route::get('/api/users/search', [UserController::class, 'searchUsers'])->name('api.users.search');

    // Campana de alertas y notificaciones push (todos los usuarios)
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/notifications/feed', [NotificationController::class, 'feed'])->name('notifications.feed');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::post('/notifications/{id}/read', [NotificationController::class, 'read'])->name('notifications.read');
    Route::put('/notifications/preferences', [NotificationController::class, 'preferences'])->name('notifications.preferences');
    Route::post('/push-subscriptions', [PushSubscriptionController::class, 'store'])->middleware('throttle:20,1')->name('push-subscriptions.store');
    Route::delete('/push-subscriptions', [PushSubscriptionController::class, 'destroy'])->name('push-subscriptions.destroy');

    /*
    | Atención al cliente
    */
    Route::middleware(['can:chat', 'conversation.visible'])->group(function () {
        Route::get('/chat', [ChatController::class, 'index'])->name('chat.index');
        Route::post('/chat/new-conversation', [ChatController::class, 'newConversation'])->name('chat.new-conversation');
        Route::post('/chat/availability', [\App\Http\Controllers\ChatRoutingController::class, 'availability'])->name('chat.availability');
        Route::get('/chat/list', [ChatController::class, 'list'])->name('chat.list');
        Route::get('/chat/line-counts', [ChatController::class, 'lineCounts'])->name('chat.line-counts');
        Route::get('/api/inbox/search', [ChatController::class, 'search'])->middleware('throttle:60,1')->name('chat.search');
        Route::get('/chat/{id}', [ChatController::class, 'show'])->name('chat.show');
        Route::get('/chat/{id}/messages', [ChatController::class, 'messages'])->name('chat.messages');
        Route::post('/chat/{id}/read', [ChatController::class, 'markRead'])->name('chat.read');
        Route::post('/chat/{id}/assign', [ChatController::class, 'assign'])->name('chat.assign');
        Route::post('/contacts/{contact}/notes', [\App\Http\Controllers\ContactNoteController::class, 'store'])->name('contacts.notes.store');
        Route::delete('/contact-notes/{note}', [\App\Http\Controllers\ContactNoteController::class, 'destroy'])->name('contacts.notes.destroy');
        Route::put('/contacts/{contact}/name', [\App\Http\Controllers\ContactNameController::class, 'update'])->middleware('throttle:60,1')->name('contacts.name');
        Route::post('/contacts/{contact}/google-retry', [\App\Http\Controllers\ContactNameController::class, 'retryGoogle'])->middleware('throttle:20,1')->name('contacts.google-retry');
        Route::put('/contacts/{contact}/marketing', [\App\Http\Controllers\Messaging\ContactMarketingController::class, 'update'])->name('contacts.marketing');
        Route::post('/contacts/{contact}/anonymize', [\App\Http\Controllers\ContactPrivacyController::class, 'anonymize'])
            ->middleware(['can:privacy.manage', 'throttle:10,1'])->name('contacts.anonymize');
        Route::post('/chat/{id}/send', [ChatController::class, 'send'])->name('chat.send');
        Route::post('/chat/messages/{message}/retry', [ChatController::class, 'retry'])->name('chat.messages.retry');
        Route::post('/chat/{id}/forward', [ChatController::class, 'forward'])->name('chat.forward');
        Route::post('/chat/{id}/toggle-ai', [ChatController::class, 'toggleAi'])->name('chat.toggle-ai');
        Route::post('/chat/{conversation}/quick-reply', [ChatController::class, 'sendQuickReply'])->name('chat.quick-reply.send');
        Route::post('/chat/{conversation}/template', [TemplateController::class, 'send'])->name('templates.send');
        Route::post('/chat/message/{message}/transcribe', [AudioController::class, 'transcribe'])->name('audio.transcribe');

        Route::get('/api/templates', [TemplateController::class, 'index'])->name('templates.index');
        Route::get('/api/quick-replies', [QuickReplyController::class, 'listarParaChat']);
        Route::get('/api/link-preview', [LinkPreviewController::class, 'show']);
        Route::get('/api/contacts/search', [ContactController::class, 'search']);

        // Multimedia
        Route::get('/api/media/gallery', [MediaController::class, 'gallery']);
        Route::post('/api/media/upload', [MediaController::class, 'upload']);
        Route::post('/api/stickers/toggle-favorite', [MediaController::class, 'toggleFavorite']);
        Route::get('/api/stickers/favorites', [MediaController::class, 'favorites']);

        // Etiquetas desde el chat
        Route::get('/api/tags', [TagController::class, 'list'])->name('tags.list');
        Route::post('/contacts/{contactId}/tags', [TagController::class, 'assign'])->name('tags.assign');
    });

    // Pin de la entrega en el mapa (asesores con pedidos o despacho).
    Route::get('/api/delivery/locate', [\App\Http\Controllers\OrderLocationController::class, 'suggest'])->middleware('throttle:60,1')->name('orders.location.suggest');
    Route::put('/orders/{order}/location', [\App\Http\Controllers\OrderLocationController::class, 'update'])->middleware('throttle:60,1')->name('orders.location.update');

    // Configuración: página con las opciones que el usuario puede abrir (el menú las agrupa aquí).
    Route::inertia('/settings', 'Settings/Index')->name('settings.index');

    Route::middleware('can:orders')->group(function () {
        Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
        Route::post('/orders', [OrderController::class, 'store'])->name('orders.store');
        Route::post('/orders/{order}/payment-link', [PaymentController::class, 'createLink'])->name('orders.payment-link');
        Route::post('/orders/{order}/assign-delivery', [OrderController::class, 'assignDelivery'])->name('orders.assignDelivery');
        Route::match(['PUT', 'POST'], '/orders/{order}/payment', [OrderController::class, 'updatePayment'])->name('orders.updatePayment');
        Route::get('/api/products/search', [ProductController::class, 'search'])->name('api.products.search');
        Route::get('/api/delivery-users', [UserController::class, 'deliveryUsers'])->name('api.delivery.users');
    });

    Route::middleware('can:alerts')->group(function () {
        Route::get('/ai-alerts', [AiAlertController::class, 'index'])->name('ai-alerts.index');
        Route::post('/ai-alerts/{alert}/approve-payment', [AiAlertController::class, 'approvePayment'])->name('ai-alerts.approve-payment');
        Route::post('/ai-alerts/{alert}/reject-payment', [AiAlertController::class, 'rejectPayment'])->name('ai-alerts.reject-payment');
        Route::post('/ai-alerts/{alert}/resolve', [AiAlertController::class, 'resolveAlert'])->name('ai-alerts.resolve');
    });

    Route::middleware('can:files')->group(function () {
        Route::get('/files', [FileManagerController::class, 'index'])->name('files.index');
        Route::post('/files/delete', [FileManagerController::class, 'destroy'])->name('files.destroy');
        Route::post('/files/send-to-chats', [FileManagerController::class, 'sendToChats'])->name('files.sendToChats');
    });

    /*
    | Logística
    */
    Route::middleware('can:delivery')->group(function () {
        Route::get('/delivery', [DeliveryController::class, 'index'])->name('delivery.index');
        Route::post('/delivery/orders/{order}/complete', [DeliveryController::class, 'completeOrder'])->middleware('throttle:60,1')->name('delivery.complete');
        Route::post('/delivery/orders/{order}/fail', [DeliveryController::class, 'failOrder'])->middleware('throttle:60,1')->name('delivery.fail');
        Route::post('/delivery/runs/{run}/finish', [DeliveryController::class, 'finishRun'])->name('delivery.runs.finish');
        Route::post('/delivery/orders/{order}/arrive', [DeliveryController::class, 'arriveOrder'])->middleware('throttle:30,1')->name('delivery.arrive');
        Route::post('/delivery/runs/{run}/location', [DeliveryController::class, 'shareLocation'])->middleware('throttle:6,1')->name('delivery.runs.location');
        Route::delete('/delivery/runs/{run}/location', [DeliveryController::class, 'stopLocationSharing'])->name('delivery.runs.location.stop');
        Route::post('/delivery/orders/{order}/move', [DeliveryController::class, 'move'])->name('delivery.move');
        Route::post('/delivery/route/optimize', [DeliveryController::class, 'optimize'])->name('delivery.optimize');
        Route::post('/delivery/runs/{run}/start', [DeliveryDispatchController::class, 'startRun'])->name('delivery.runs.start');
    });

    Route::middleware('can:chat.routing')->group(function () {
        Route::get('/settings/chat-routing', [\App\Http\Controllers\ChatRoutingController::class, 'index'])->name('chat-routing.index');
        Route::put('/settings/chat-routing', [\App\Http\Controllers\ChatRoutingController::class, 'update'])->name('chat-routing.update');
        Route::put('/settings/chat-routing/agents/{user}', [\App\Http\Controllers\ChatRoutingController::class, 'updateAgent'])->name('chat-routing.agent');
    });

    Route::middleware('can:delivery.settle')->group(function () {
        Route::get('/delivery/dispatch', [DeliveryDispatchController::class, 'index'])->name('delivery.dispatch');
        Route::get('/delivery/dispatch/runs/{run}/manifest', [\App\Http\Controllers\DeliveryReportController::class, 'manifest'])->name('delivery.dispatch.runs.manifest');
        Route::get('/delivery/metrics', [\App\Http\Controllers\DeliveryReportController::class, 'metrics'])->name('delivery.metrics');
        Route::get('/delivery/dispatch/live', [DeliveryDispatchController::class, 'live'])->middleware('throttle:60,1')->name('delivery.dispatch.live');
        Route::post('/delivery/dispatch/runs', [DeliveryDispatchController::class, 'storeRun'])->name('delivery.dispatch.runs.store');
        Route::put('/delivery/dispatch/runs/{run}/courier', [DeliveryDispatchController::class, 'assignCourier'])->name('delivery.dispatch.runs.courier');
        Route::post('/delivery/dispatch/runs/{run}/orders/{order}', [DeliveryDispatchController::class, 'assignOrder'])->name('delivery.dispatch.runs.orders.store');
        Route::delete('/delivery/dispatch/runs/{run}/orders/{order}', [DeliveryDispatchController::class, 'removeOrder'])->name('delivery.dispatch.runs.orders.destroy');
        Route::post('/delivery/dispatch/orders/{order}/reschedule', [DeliveryDispatchController::class, 'rescheduleOrder'])->name('delivery.dispatch.orders.reschedule');
        Route::post('/delivery/dispatch/orders/{order}/cancel', [DeliveryDispatchController::class, 'cancelFailedOrder'])->name('delivery.dispatch.orders.cancel');
        Route::get('/delivery/schedules', [DeliveryController::class, 'schedules'])->name('delivery.schedules');
        Route::post('/delivery/schedules', [DeliveryController::class, 'storeSchedule'])->name('delivery.schedules.store');
        Route::put('/delivery/schedules/{schedule}', [DeliveryController::class, 'updateSchedule'])->name('delivery.schedules.update');
        Route::delete('/delivery/schedules/{schedule}', [DeliveryController::class, 'destroySchedule'])->name('delivery.schedules.destroy');
        Route::post('/delivery/schedule-exceptions', [DeliveryController::class, 'storeScheduleException'])->name('delivery.schedule-exceptions.store');
        Route::delete('/delivery/schedule-exceptions/{exception}', [DeliveryController::class, 'destroyScheduleException'])->name('delivery.schedule-exceptions.destroy');
        Route::get('/delivery/settlement', [DeliveryController::class, 'settlement'])->name('delivery.settlement');
        Route::post('/delivery/settlement', [DeliveryController::class, 'close'])->name('delivery.settlement.close');
        Route::put('/delivery/settings', [DeliveryController::class, 'updateSettings'])->name('delivery.settings.update');
    });

    /*
    | Catálogo
    */
    Route::middleware('can:products.manage')->group(function () {
        Route::get('/admin/products', [ProductController::class, 'index'])->name('admin.products.index');
        Route::get('/admin/products/import', [\App\Http\Controllers\ProductImportController::class, 'index'])->name('admin.products.import');
        Route::post('/admin/products/import', [\App\Http\Controllers\ProductImportController::class, 'analyze'])->middleware('throttle:20,1')->name('admin.products.import.analyze');
        Route::post('/admin/products/import/{import}/preview', [\App\Http\Controllers\ProductImportController::class, 'preview'])->name('admin.products.import.preview');
        Route::post('/admin/products/import/{import}/confirm', [\App\Http\Controllers\ProductImportController::class, 'confirm'])->name('admin.products.import.confirm');
        Route::get('/admin/products/import/{import}', [\App\Http\Controllers\ProductImportController::class, 'show'])->name('admin.products.import.show');
        Route::post('/admin/products', [ProductController::class, 'store'])->name('admin.products.store');
        Route::put('/admin/products/{product}', [ProductController::class, 'update'])->name('admin.products.update');
        Route::delete('/admin/products/{product}', [ProductController::class, 'destroy'])->name('admin.products.destroy');
    });

    /*
    | Reportes
    */
    Route::middleware('can:audit')->prefix('audits')->name('audits.')->group(function () {
        $c = \App\Http\Controllers\Audit\AuditController::class;
        Route::get('/', [$c, 'index'])->name('index');
        Route::post('/', [$c, 'store'])->name('store');
        Route::get('/{audit}', [$c, 'show'])->name('show');
        Route::put('/{audit}/notes', [$c, 'notes'])->name('notes');
        Route::post('/{audit}/close', [$c, 'close'])->name('close');
        Route::post('/{audit}/minutes', [$c, 'regenerate'])->middleware('throttle:5,1')->name('minutes');
        Route::post('/{audit}/commitments', [$c, 'storeCommitment'])->name('commitments.store');
        Route::put('/commitments/{commitment}', [$c, 'updateCommitment'])->name('commitments.update');
        Route::delete('/commitments/{commitment}', [$c, 'destroyCommitment'])->name('commitments.destroy');
    });
    Route::get('/audits/{audit}/room', [\App\Http\Controllers\Audit\AuditRoomController::class, 'show'])->name('audits.room');
    Route::post('/audits/{audit}/room/token', [\App\Http\Controllers\Audit\AuditRoomController::class, 'token'])->middleware('throttle:30,1')->name('audits.room.token');
    Route::get('/my-commitments', [\App\Http\Controllers\Audit\AuditController::class, 'mine'])->name('commitments.mine');
    Route::put('/my-commitments/{commitment}', [\App\Http\Controllers\Audit\AuditController::class, 'markMine'])->name('commitments.mine.update');

    Route::middleware('can:audit')->prefix('audit')->name('audit.')->group(function () {
        $a = \App\Http\Controllers\Audit\AuditAssistantController::class;
        Route::get('/', [$a, 'index'])->name('index');
        Route::post('/ask', [$a, 'ask'])->middleware('throttle:20,1')->name('ask');
        Route::post('/transcribe', [$a, 'transcribe'])->middleware('throttle:30,1')->name('transcribe');
    });

    Route::middleware('can:audit')->prefix('reports/daily-summaries')->name('reports.summaries.')->group(function () {
        $d = \App\Http\Controllers\Audit\DailySummaryController::class;
        Route::get('/', [$d, 'index'])->name('index');
        Route::put('/settings', [$d, 'update'])->middleware('can:audit.manage')->name('settings');
        Route::post('/run', [$d, 'run'])->middleware(['can:audit.manage', 'throttle:10,1'])->name('run');
    });

    Route::middleware('can:reports')->group(function () {
        Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
        Route::get('/reports/ai', \App\Http\Controllers\AiPerformanceController::class)->name('reports.ai');
        Route::get('/api/reports/orders-by-seller/{user}', [ReportController::class, 'ordersBySeller'])->name('api.reports.ordersBySeller');
        Route::get('/api/reports/orders-by-repartidor/{user}', [ReportController::class, 'ordersByRepartidor'])->name('api.reports.ordersByRepartidor');
    });

    /*
    | Inteligencia artificial
    */
    Route::middleware('can:ai.manage')->group(function () {
        Route::get('/ai-settings', [AiSettingController::class, 'index'])->name('ai-settings.index');
        Route::post('/ai-settings/update', [AiSettingController::class, 'updateSettings'])->name('ai-settings.update');
        Route::put('/ai-settings/engine', [AiSettingController::class, 'updateEngine'])->name('ai-settings.engine.update');
        Route::post('/ai-settings/engine/test', [AiSettingController::class, 'testEngine'])->middleware('throttle:10,1')->name('ai-settings.engine.test');

        Route::get('/ai-prompt', [AiPromptController::class, 'edit'])->name('ai-prompt.edit');
        Route::post('/ai-prompt/versions', [AiPromptController::class, 'store'])->name('ai-prompt.store');
        Route::post('/ai-prompt/versions/{version}/activate', [AiPromptController::class, 'activate'])->name('ai-prompt.activate');
        Route::post('/ai-prompt/simulate', [AiPromptController::class, 'simulate'])->middleware('throttle:30,1')->name('ai-prompt.simulate');
        Route::get('/ai-turns', [AiPromptController::class, 'turns'])->name('ai-turns.index');
        Route::post('/ai-tests', [\App\Http\Controllers\AiTestController::class, 'store'])->name('ai-tests.store');
        Route::post('/ai-tests/examples', [\App\Http\Controllers\AiTestController::class, 'examples'])->name('ai-tests.examples');
        Route::post('/ai-tests/finalize', [\App\Http\Controllers\AiTestController::class, 'finalize'])->name('ai-tests.finalize');
        Route::put('/ai-tests/{case}', [\App\Http\Controllers\AiTestController::class, 'update'])->name('ai-tests.update');
        Route::delete('/ai-tests/{case}', [\App\Http\Controllers\AiTestController::class, 'destroy'])->name('ai-tests.destroy');
        Route::post('/ai-tests/{case}/run', [\App\Http\Controllers\AiTestController::class, 'run'])->middleware('throttle:60,1')->name('ai-tests.run');
        Route::post('/ai-settings/payment-methods', [AiSettingController::class, 'storePaymentMethod'])->name('ai-settings.payment-methods.store');
        Route::put('/ai-settings/payment-methods/{id}', [AiSettingController::class, 'updatePaymentMethod'])->name('ai-settings.payment-methods.update');
        Route::delete('/ai-settings/payment-methods/{id}', [AiSettingController::class, 'destroyPaymentMethod'])->name('ai-settings.payment-methods.destroy');
        Route::post('/ai-settings/delivery-zones', [AiSettingController::class, 'storeDeliveryZone'])->name('ai-settings.delivery-zones.store');
        Route::put('/ai-settings/delivery-zones/{id}', [AiSettingController::class, 'updateDeliveryZone'])->name('ai-settings.delivery-zones.update');
        Route::delete('/ai-settings/delivery-zones/{id}', [AiSettingController::class, 'destroyDeliveryZone'])->name('ai-settings.delivery-zones.destroy');

        Route::prefix('ia-sections')->name('ia-sections.')->group(function () {
            Route::get('/', [IaSectionController::class, 'index'])->name('index');
            Route::post('/sections', [IaSectionController::class, 'storeSection'])->name('sections.store');
            Route::put('/sections/{section}', [IaSectionController::class, 'updateSection'])->name('sections.update');
            Route::delete('/sections/{section}', [IaSectionController::class, 'destroySection'])->name('sections.destroy');
            Route::post('/sections/{section}/products', [IaSectionController::class, 'assignProducts'])->name('sections.products');
            Route::post('/sections/{section}/resources', [IaSectionController::class, 'assignResourceToSection'])->name('sections.resources.assign');
            Route::delete('/sections/{section}/resources/{resource}', [IaSectionController::class, 'unassignResourceFromSection'])->name('sections.resources.unassign');
            Route::post('/resources', [IaSectionController::class, 'storeResource'])->name('resources.store');
            Route::put('/resources/{resource}', [IaSectionController::class, 'updateResource'])->name('resources.update');
            Route::delete('/resources/{resource}', [IaSectionController::class, 'destroyResource'])->name('resources.destroy');
        });
    });

    /*
    | Automatizaciones
    */
    Route::middleware('can:automations.manage')->prefix('flows')->name('flows.')->group(function () {
        Route::get('/', [FlowController::class, 'index'])->name('index');
        Route::post('/', [FlowController::class, 'store'])->name('store');
        Route::get('/runs', [FlowRunController::class, 'index'])->name('runs.index');
        Route::get('/runs/{run}', [FlowRunController::class, 'show'])->name('runs.show');
        Route::post('/runs/{run}/cancel', [FlowRunController::class, 'cancel'])->name('runs.cancel');
        Route::get('/conversations', [FlowController::class, 'conversations'])->name('conversations');
        Route::post('/upload', [FlowController::class, 'upload'])->middleware('throttle:30,1')->name('upload');
        Route::post('/import-automations', [FlowController::class, 'importAutomations'])->name('import-automations');
        Route::get('/{flow}/edit', [FlowController::class, 'edit'])->name('edit');
        Route::put('/{flow}', [FlowController::class, 'update'])->name('update');
        Route::delete('/{flow}', [FlowController::class, 'destroy'])->name('destroy');
        Route::post('/{flow}/publish', [FlowController::class, 'publish'])->name('publish');
        Route::post('/{flow}/toggle', [FlowController::class, 'toggle'])->name('toggle');
        Route::post('/{flow}/duplicate', [FlowController::class, 'duplicate'])->name('duplicate');
        Route::post('/{flow}/test', [FlowController::class, 'test'])->middleware('throttle:20,1')->name('test');
        Route::post('/{flow}/versions/{version}/restore', [FlowController::class, 'restore'])->name('restore');
    });

    /*
    | Etiquetas y reglas
    */
    Route::middleware('can:tags.manage')->group(function () {
        Route::get('/tags', [TagController::class, 'index'])->name('tags.index');
        Route::get('/tags/{id}', [TagController::class, 'show'])->name('tags.show');
        Route::post('/tags', [TagController::class, 'store'])->name('tags.store');
        Route::put('/tags/{id}', [TagController::class, 'update'])->name('tags.update');
        Route::delete('/tags/{id}', [TagController::class, 'destroy'])->name('tags.destroy');

        Route::get('/admin/tag-rules', [TagRuleController::class, 'index'])->name('admin.tag-rules.index');
        Route::post('/admin/tag-rules', [TagRuleController::class, 'store'])->name('admin.tag-rules.store');
        Route::put('/admin/tag-rules/{id}', [TagRuleController::class, 'update'])->name('admin.tag-rules.update');
        Route::delete('/admin/tag-rules/{id}', [TagRuleController::class, 'destroy'])->name('admin.tag-rules.destroy');
    });

    /*
    | Respuestas rápidas (comandos)
    */
    Route::middleware('can:quick-replies.manage')->prefix('admin')->name('admin.')->group(function () {
        Route::get('/quick-replies', [QuickReplyController::class, 'index'])->name('quick-replies.index');
        Route::post('/quick-replies', [QuickReplyController::class, 'store'])->name('quick-replies.store');
        Route::put('/quick-replies/{id}', [QuickReplyController::class, 'update'])->name('quick-replies.update');
        Route::delete('/quick-replies/{id}', [QuickReplyController::class, 'destroy'])->name('quick-replies.destroy');
        Route::post('/quick-replies/categories', [QuickReplyController::class, 'storeCategory'])->name('quick-replies.categories.store');
        Route::put('/quick-replies/categories/{id}', [QuickReplyController::class, 'updateCategory'])->name('quick-replies.categories.update');
        Route::delete('/quick-replies/categories/{id}', [QuickReplyController::class, 'destroyCategory'])->name('quick-replies.categories.destroy');
        Route::post('/quick-replies/files', [QuickReplyController::class, 'uploadFile'])->name('quick-replies.files.upload');
        Route::delete('/quick-replies/files/{id}', [QuickReplyController::class, 'destroyFile'])->name('quick-replies.files.destroy');
        Route::post('/quick-replies/links', [QuickReplyController::class, 'storeLink'])->name('quick-replies.links.store');
        Route::delete('/quick-replies/links/{id}', [QuickReplyController::class, 'destroyLink'])->name('quick-replies.links.destroy');
    });

    /*
    | Administración
    */
    Route::middleware('can:contacts.export')->group(function () {
        Route::get('/admin/export', [ExportController::class, 'index'])->name('admin.exports.index');
        Route::get('/admin/export/download', [ExportController::class, 'download'])->name('admin.exports.download');
    });

    Route::middleware('can:payments')->prefix('payments')->name('payments.')->group(function () {
        Route::get('/', [PaymentController::class, 'index'])->name('index');
        Route::post('/{payment}/approve', [PaymentController::class, 'approve'])->name('approve');
        Route::post('/{payment}/reject', [PaymentController::class, 'reject'])->name('reject');
        Route::post('/reconcile', [PaymentController::class, 'reconcile'])->middleware('throttle:6,1')->name('reconcile');
        Route::post('/{payment}/refund', [PaymentController::class, 'refund'])->middleware('can:payments.manage')->name('refund');
    });

    Route::middleware('can:google_contacts.manage')->prefix('settings/google-contacts')->name('settings.google-contacts.')->group(function () {
        $g = \App\Http\Controllers\Integrations\GoogleContactsController::class;
        Route::get('/', [$g, 'edit'])->name('edit');
        Route::get('/connect', [$g, 'connect'])->name('connect');
        Route::get('/callback', [$g, 'callback'])->name('callback');
        Route::put('/', [$g, 'update'])->middleware('throttle:20,1')->name('update');
        Route::post('/sync', [$g, 'sync'])->middleware('throttle:10,1')->name('sync');
        Route::delete('/', [$g, 'disconnect'])->name('disconnect');
    });

    Route::middleware('can:telephony.manage')->prefix('settings/telephony')->name('settings.telephony.')->group(function () {
        $c = \App\Http\Controllers\Telephony\TelephonySettingsController::class;
        Route::get('/', [$c, 'edit'])->name('edit');
        Route::put('/', [$c, 'update'])->middleware('throttle:20,1')->name('update');
        Route::post('/test', [$c, 'test'])->middleware('throttle:10,1')->name('test');
        Route::get('/available', [$c, 'available'])->middleware('throttle:20,1')->name('available');
        Route::post('/numbers', [$c, 'connect'])->middleware('throttle:20,1')->name('numbers.connect');
        Route::delete('/numbers/{number}', [$c, 'disconnect'])->name('numbers.disconnect');
        Route::post('/rotate-webhook', [$c, 'rotateWebhook'])->name('rotate-webhook');
    });
    Route::get('/calls', [\App\Http\Controllers\Telephony\CallController::class, 'index'])->middleware('can:calls')->name('calls.index');
    Route::middleware('can:calls')->prefix('phone')->name('phone.')->group(function () {
        $p = \App\Http\Controllers\Telephony\PhoneController::class;
        Route::get('/token', [$p, 'token'])->middleware('throttle:30,1')->name('token');
        Route::post('/presence', [$p, 'presence'])->middleware('throttle:60,1')->name('presence');
        Route::get('/lookup', [$p, 'lookup'])->middleware('throttle:60,1')->name('lookup');
        Route::post('/calls/{call}/answered', [$p, 'answered'])->name('answered');
        Route::post('/dial', [$p, 'dial'])->middleware('throttle:20,1')->name('dial');
    });

    Route::middleware('can:payments.manage')->prefix('settings/culqi')->name('settings.culqi.')->group(function () {
        Route::get('/', [CulqiSettingsController::class, 'edit'])->name('edit');
        Route::put('/', [CulqiSettingsController::class, 'update'])->name('update');
        Route::post('/test', [CulqiSettingsController::class, 'test'])->middleware('throttle:10,1')->name('test');
        Route::post('/rotate-webhook', [CulqiSettingsController::class, 'rotateWebhook'])->name('rotate-webhook');
    });

    Route::middleware('can:alerts.manage')->prefix('settings/alerts')->name('settings.alerts.')->group(function () {
        Route::get('/', [AlertSettingsController::class, 'edit'])->name('edit');
        Route::put('/', [AlertSettingsController::class, 'update'])->name('update');
        Route::post('/test', [AlertSettingsController::class, 'test'])->middleware('throttle:10,1')->name('test');
        Route::post('/health', [AlertSettingsController::class, 'runHealth'])->middleware('throttle:6,1')->name('health');
    });

    Route::middleware('can:api.manage')->prefix('settings/api')->name('settings.api.')->controller(\App\Http\Controllers\Settings\ApiController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/clients', 'storeClient')->middleware('throttle:10,1')->name('clients.store');
        Route::post('/clients/{client}/token', 'rotateToken')->middleware('throttle:10,1')->name('clients.token');
        Route::put('/clients/{client}/toggle', 'toggleClient')->name('clients.toggle');
        Route::delete('/clients/{client}', 'destroyClient')->name('clients.destroy');
        Route::post('/webhooks', 'storeWebhook')->middleware('throttle:10,1')->name('webhooks.store');
        Route::put('/webhooks/{endpoint}', 'updateWebhook')->name('webhooks.update');
        Route::post('/webhooks/{endpoint}/secret', 'rotateSecret')->middleware('throttle:10,1')->name('webhooks.secret');
        Route::post('/webhooks/{endpoint}/test', 'testWebhook')->middleware('throttle:10,1')->name('webhooks.test');
        Route::delete('/webhooks/{endpoint}', 'destroyWebhook')->name('webhooks.destroy');
        Route::post('/deliveries/{delivery}/retry', 'retryDelivery')->middleware('throttle:20,1')->name('deliveries.retry');
        Route::get('/docs', [\App\Http\Controllers\Integrations\IntegrationDocsController::class, 'show'])->defaults('doc', 'api')->name('docs');
        Route::get('/docs/download', [\App\Http\Controllers\Integrations\IntegrationDocsController::class, 'download'])->defaults('doc', 'api')->name('docs.download');
    });

    Route::middleware('can:catalog.manage')->group(function () {
        Route::get('/settings/integrations/{doc}', [\App\Http\Controllers\Integrations\IntegrationDocsController::class, 'show'])
            ->whereIn('doc', ['pedidos', 'catalogo'])->name('integrations.docs');
        Route::get('/settings/integrations/{doc}/download', [\App\Http\Controllers\Integrations\IntegrationDocsController::class, 'download'])
            ->whereIn('doc', ['pedidos', 'catalogo'])->name('integrations.docs.download');
    });

    Route::middleware('can:catalog.manage')->prefix('settings/catalog')->name('catalog.')->group(function () {
        Route::get('/', [CatalogSourceController::class, 'index'])->name('index');
        Route::post('/sources', [CatalogSourceController::class, 'store'])->name('sources.store');
        Route::put('/sources/{source}', [CatalogSourceController::class, 'update'])->name('sources.update');
        Route::delete('/sources/{source}', [CatalogSourceController::class, 'destroy'])->name('sources.destroy');
        Route::post('/sources/{source}/test', [CatalogSourceController::class, 'test'])->middleware('throttle:10,1')->name('sources.test');
        Route::post('/sources/{source}/sync', [CatalogSourceController::class, 'sync'])->middleware('throttle:6,1')->name('sources.sync');
        Route::post('/sources/{source}/rotate-webhook', [CatalogSourceController::class, 'rotateWebhook'])->name('sources.rotate-webhook');
        Route::post('/sources/{source}/reveal-webhook', [CatalogSourceController::class, 'revealWebhook'])->name('sources.reveal-webhook');
        Route::post('/info', [InfoSourceController::class, 'store'])->name('info.store');
        Route::put('/info/{infoSource}', [InfoSourceController::class, 'update'])->name('info.update');
        Route::delete('/info/{infoSource}', [InfoSourceController::class, 'destroy'])->name('info.destroy');
        Route::post('/info/{infoSource}/test', [InfoSourceController::class, 'test'])->middleware('throttle:10,1')->name('info.test');
    });

    Route::middleware('can:catalog.manage')->prefix('settings/order-sync')->name('order-sync.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Orders\OrderSyncController::class, 'edit'])->name('edit');
        Route::put('/', [\App\Http\Controllers\Orders\OrderSyncController::class, 'update'])->name('update');
        Route::post('/test', [\App\Http\Controllers\Orders\OrderSyncController::class, 'test'])->middleware('throttle:10,1')->name('test');
        Route::post('/deliveries/{delivery}/retry', [\App\Http\Controllers\Orders\OrderSyncController::class, 'retry'])->name('retry');
        Route::post('/retry-failed', [\App\Http\Controllers\Orders\OrderSyncController::class, 'retryFailed'])->middleware('throttle:6,1')->name('retry-failed');
        Route::post('/rotate-secret', [\App\Http\Controllers\Orders\OrderSyncController::class, 'rotateSecret'])->name('rotate-secret');
        Route::post('/reveal-secret', [\App\Http\Controllers\Orders\OrderSyncController::class, 'revealSecret'])->name('reveal-secret');
    });

    Route::middleware('can:campaigns.manage')->group(function () {
        Route::get('/settings/customer-messages', [\App\Http\Controllers\Messaging\CustomerMessageController::class, 'edit'])->name('customer-messages.edit');
        Route::put('/settings/customer-messages', [\App\Http\Controllers\Messaging\CustomerMessageController::class, 'update'])->name('customer-messages.update');
        Route::post('/settings/whatsapp-templates/sync', [\App\Http\Controllers\Messaging\CustomerMessageController::class, 'syncTemplates'])
            ->middleware('throttle:6,1')->name('whatsapp-templates.sync');

        Route::post('/campaigns/preview', [\App\Http\Controllers\Messaging\CampaignController::class, 'preview'])->middleware('throttle:60,1')->name('campaigns.preview');
        Route::post('/campaigns/{campaign}/launch', [\App\Http\Controllers\Messaging\CampaignController::class, 'launch'])->middleware('throttle:10,1')->name('campaigns.launch');
        Route::post('/campaigns/{campaign}/pause', [\App\Http\Controllers\Messaging\CampaignController::class, 'pause'])->name('campaigns.pause');
        Route::post('/campaigns/{campaign}/resume', [\App\Http\Controllers\Messaging\CampaignController::class, 'resume'])->name('campaigns.resume');
        Route::post('/campaigns/{campaign}/cancel', [\App\Http\Controllers\Messaging\CampaignController::class, 'cancel'])->name('campaigns.cancel');
        Route::resource('campaigns', \App\Http\Controllers\Messaging\CampaignController::class);
    });

    Route::middleware('can:storage.manage')->prefix('settings/storage')->name('settings.storage.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Settings\StorageController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\Settings\StorageController::class, 'store'])->middleware('throttle:10,1')->name('store');
        Route::post('/local', [\App\Http\Controllers\Settings\StorageController::class, 'useLocal'])->name('local');
        Route::put('/{config}', [\App\Http\Controllers\Settings\StorageController::class, 'update'])->middleware('throttle:10,1')->name('update');
        Route::post('/{config}/test', [\App\Http\Controllers\Settings\StorageController::class, 'test'])->middleware('throttle:10,1')->name('test');
        Route::post('/{config}/activate', [\App\Http\Controllers\Settings\StorageController::class, 'activate'])->middleware('throttle:10,1')->name('activate');
        Route::delete('/{config}', [\App\Http\Controllers\Settings\StorageController::class, 'destroy'])->name('destroy');
        Route::post('/migrations/{migration}/pause', [\App\Http\Controllers\Settings\StorageController::class, 'pauseMigration'])->name('migrations.pause');
        Route::post('/migrations/{migration}/resume', [\App\Http\Controllers\Settings\StorageController::class, 'resumeMigration'])->name('migrations.resume');
        Route::post('/migrations/{migration}/cancel', [\App\Http\Controllers\Settings\StorageController::class, 'cancelMigration'])->name('migrations.cancel');
    });

    Route::middleware('can:system.manage')->prefix('settings/system')->name('system.')->group(function () {
        Route::get('/', [\App\Http\Controllers\System\SystemController::class, 'index'])->name('index');
        Route::post('/backups', [\App\Http\Controllers\System\SystemController::class, 'backup'])->middleware('throttle:3,10')->name('backups.run');
        Route::post('/backups/{backup}/verify', [\App\Http\Controllers\System\SystemController::class, 'verify'])->middleware('throttle:3,10')->name('backups.verify');
        Route::post('/errors/{error}/resolve', [\App\Http\Controllers\System\SystemController::class, 'resolveError'])->name('errors.resolve');
        Route::post('/errors/resolve-all', [\App\Http\Controllers\System\SystemController::class, 'resolveAllErrors'])->name('errors.resolve-all');
        Route::put('/retention', [\App\Http\Controllers\System\SystemController::class, 'updateRetention'])->name('retention.update');
    });

    Route::middleware('can:whatsapp.manage')->prefix('settings/whatsapp')->name('settings.whatsapp.')->group(function () {
        Route::get('/', [WhatsAppSettingsController::class, 'edit'])->name('edit');
        Route::put('/', [WhatsAppSettingsController::class, 'update'])->name('update');
        Route::post('/test', [WhatsAppSettingsController::class, 'test'])->name('test');
        Route::post('/lines', [\App\Http\Controllers\WhatsAppLinesController::class, 'store'])->name('lines.store');
        Route::put('/lines/{line}', [\App\Http\Controllers\WhatsAppLinesController::class, 'update'])->name('lines.update');
        Route::post('/lines/{line}/test', [\App\Http\Controllers\WhatsAppLinesController::class, 'test'])->middleware('throttle:10,1')->name('lines.test');
        Route::post('/lines/{line}/toggle', [\App\Http\Controllers\WhatsAppLinesController::class, 'toggle'])->name('lines.toggle');
    });

    Route::middleware('can:whatsapp.manage')->prefix('settings/meta')->name('settings.meta.')->group(function () {
        Route::get('/', [\App\Http\Controllers\MetaPagesController::class, 'edit'])->name('edit');
        Route::post('/pages', [\App\Http\Controllers\MetaPagesController::class, 'store'])->name('store');
        Route::put('/pages/{page}', [\App\Http\Controllers\MetaPagesController::class, 'update'])->name('update');
        Route::post('/pages/{page}/test', [\App\Http\Controllers\MetaPagesController::class, 'test'])->middleware('throttle:10,1')->name('test');
        Route::delete('/pages/{page}', [\App\Http\Controllers\MetaPagesController::class, 'destroy'])->name('destroy');
    });

    Route::middleware('can:personal_whatsapp')->prefix('personal-whatsapp')->name('personal-whatsapp.')->group(function () {
        $c = \App\Http\Controllers\Evolution\PersonalWhatsAppController::class;
        Route::get('/', [$c, 'index'])->name('index');
        Route::put('/server', [$c, 'saveServer'])->middleware('can:personal_whatsapp.manage')->name('server');
        Route::get('/available', [$c, 'available'])->name('available');
        Route::post('/forward', [$c, 'forward'])->middleware('throttle:20,1')->name('forward');
        Route::post('/', [$c, 'store'])->middleware('throttle:10,1')->name('store');
        Route::get('/{account}/qr', [$c, 'qr'])->middleware('throttle:40,1')->name('qr');
        Route::post('/{account}/refresh', [$c, 'refresh'])->middleware('throttle:20,1')->name('refresh');
        Route::post('/{account}/chats/sync', [$c, 'syncChats'])->middleware('throttle:6,1')->name('chats.sync');
        Route::get('/{account}/chats', [$c, 'chats'])->name('chats');
        Route::post('/{account}/test', [$c, 'sendTest'])->middleware('throttle:10,1')->name('test');
        Route::put('/{account}', [$c, 'update'])->name('update');
        Route::post('/{account}/logout', [$c, 'logout'])->name('logout');
        Route::delete('/{account}', [$c, 'destroy'])->name('destroy');
    });

    Route::middleware('can:whatsapp.manage')->prefix('groups')->name('groups.')->group(function () {
        $c = \App\Http\Controllers\WhatsAppGroupsController::class;
        Route::get('/', [$c, 'index'])->name('index');
        Route::post('/', [$c, 'store'])->middleware('throttle:10,1')->name('store');
        Route::put('/{group}', [$c, 'update'])->name('update');
        Route::post('/{group}/sync', [$c, 'sync'])->middleware('throttle:20,1')->name('sync');
        Route::post('/{group}/link', [$c, 'resetLink'])->name('link');
        Route::post('/{group}/remove', [$c, 'removeParticipant'])->name('remove');
        Route::post('/{group}/requests', [$c, 'answerRequest'])->name('requests');
        Route::post('/{group}/invite', [$c, 'sendInvite'])->name('invite');
        Route::get('/{group}/chat', [$c, 'chat'])->name('chat');
        Route::delete('/{group}', [$c, 'destroy'])->name('destroy');
    });

    Route::middleware('can:users.manage')->prefix('admin')->name('admin.')->group(function () {
        Route::get('/users', [AdminUserController::class, 'index'])->name('users.index');
        Route::post('/users', [AdminUserController::class, 'store'])->name('users.store');
        Route::put('/users/{user}', [AdminUserController::class, 'update'])->name('users.update');
        Route::delete('/users/{user}/two-factor', [\App\Http\Controllers\Auth\TwoFactorController::class, 'reset'])->name('users.two-factor.reset');
    });
});

require __DIR__.'/auth.php';
