<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\WhatsAppController;
use App\Http\Controllers\Admin\UserController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\TagController;
use App\Http\Controllers\ContactController;
use App\Events\TestBroadcast;
use App\Http\Controllers\Admin\TagRuleController;
use App\Http\Controllers\TemplateController;
use App\Http\Controllers\AudioController;
use App\Http\Controllers\AiSettingController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\AiAlertController;
use App\Http\Controllers\DeliveryController;
use App\Http\Controllers\InternalChatController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\IaSectionController;
use App\Http\Controllers\AutomationController;
Route::get('/webhook/whatsapp', [WhatsAppController::class, 'verifyWebhook']);
Route::post('/webhook/whatsapp', [WhatsAppController::class, 'receiveMessage'])
     ->middleware('meta.signature');
// Ruta de pruebas sin middleware meta.signature
Route::post('/webhook/test-ad', [WhatsAppController::class, 'receiveMessage']);
Route::get('/', function () {
    return Inertia::render('Welcome', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
        'laravelVersion' => Application::VERSION,
        'phpVersion' => PHP_VERSION,
    ]);
});

Route::get('/dashboard', function () {
    return Inertia::render('Dashboard');
})->middleware(['auth', 'verified'])->name('dashboard');
Route::middleware('auth')->prefix('admin')->name('admin.')->group(function () {
    Route::get('/users', [UserController::class, 'index'])->name('users.index');
    Route::post('/users', [UserController::class, 'store'])->name('users.store');
});
Route::middleware('auth')->group(function () {
    
    //Chats
    Route::get('/chat', [ChatController::class, 'index'])->name('chat.index');
    Route::get('/chat/{id}', [ChatController::class, 'show'])->name('chat.show');
    Route::post('/chat/{id}/send', [ChatController::class, 'send'])->name('chat.send');
    //tags
    Route::get('/tags', [TagController::class, 'index'])->name('tags.index');
    Route::get('/tags/{id}', [TagController::class, 'show'])->name('tags.show');
    Route::post('/tags', [TagController::class, 'store'])->name('tags.store');
    Route::put('/tags/{id}', [TagController::class, 'update'])->name('tags.update');
    Route::delete('/tags/{id}', [TagController::class, 'destroy'])->name('tags.destroy');
    Route::post('/contacts/{contactId}/tags', [TagController::class, 'assign'])->name('tags.assign');
    Route::get('/api/tags', [TagController::class, 'list'])->name('tags.list');
    //Link preview - links
    Route::get('/api/link-preview', [App\Http\Controllers\LinkPreviewController::class, 'show']);
    //Multimedia 
    Route::get('/api/media/gallery', [App\Http\Controllers\MediaController::class, 'gallery']);
    Route::post('/api/media/upload', [App\Http\Controllers\MediaController::class, 'upload']);
    Route::post('/api/stickers/toggle-favorite', [App\Http\Controllers\MediaController::class, 'toggleFavorite']);
    Route::get('/api/stickers/favorites', [App\Http\Controllers\MediaController::class, 'favorites']);
    //buscador contactos - reenviar 
    Route::get('/api/contacts/search', [App\Http\Controllers\ContactController::class, 'search']);
    Route::post('/chat/{id}/forward', [ChatController::class, 'forward'])->name('chat.forward');
    //Gestor de arhivos generales 
    Route::get('/files', [App\Http\Controllers\FileManagerController::class, 'index'])->name('files.index');
    Route::post('/files/delete', [App\Http\Controllers\FileManagerController::class, 'destroy'])->name('files.destroy');
    Route::post('/files/send-to-chats', [App\Http\Controllers\FileManagerController::class, 'sendToChats'])->name('files.sendToChats');
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    //enviar comandos
    Route::post('/chat/{conversation}/quick-reply', [ChatController::class, 'sendQuickReply'])->name('chat.quick-reply.send');
    //Exportar contactos 
    Route::get('/admin/export', [App\Http\Controllers\Admin\ExportController::class, 'index'])->name('admin.exports.index');
    Route::get('/admin/export/download', [App\Http\Controllers\Admin\ExportController::class, 'download'])->name('admin.exports.download');
    //Templates iniciar conversacion 
    Route::get('/api/templates', [TemplateController::class, 'index'])->name('templates.index');
    Route::post('/chat/{conversation}/template', [TemplateController::class, 'send'])->name('templates.send');
    //transcribir 
    Route::post('/chat/message/{message}/transcribe', [AudioController::class, 'transcribe'])->name('audio.transcribe');

    Route::post('/automations/{automation}/reset', [AutomationController::class, 'resetProgress'])
        ->name('automations.reset');
    //Integraciones
    Route::post('/orders/store', [OrderController::class, 'storeOrUpdate'])->name('orders.store');
    Route::get('/ai-settings', [AiSettingController::class, 'index'])->name('ai-settings.index');
    Route::post('/ai-settings/update', [AiSettingController::class, 'updateSettings'])->name('ai-settings.update');
    Route::post('/ai-settings/payment-methods', [AiSettingController::class, 'storePaymentMethod'])->name('ai-settings.payment-methods.store');
    Route::post('/ai-settings/delivery-zones', [AiSettingController::class, 'storeDeliveryZone'])->name('ai-settings.delivery-zones.store');
    // Panel y acciones del Repartidor
    Route::get('/delivery', [DeliveryController::class, 'index'])->name('delivery.index');
    Route::post('/delivery/orders/{order}/messages', [DeliveryController::class, 'sendMessage'])->name('delivery.messages.store');
    Route::post('/delivery/orders/{order}/complete', [DeliveryController::class, 'completeOrder'])->name('delivery.complete');
    // Centro de Alertas e Insights de IA
    Route::get('/ai-alerts', [AiAlertController::class, 'index'])->name('ai-alerts.index');
    Route::post('/ai-alerts/{alert}/approve-payment', [AiAlertController::class, 'approvePayment'])->name('ai-alerts.approve-payment');
    Route::post('/ai-alerts/{alert}/reject-payment', [AiAlertController::class, 'rejectPayment'])->name('ai-alerts.reject-payment');
    Route::post('/ai-alerts/{alert}/resolve', [AiAlertController::class, 'resolveAlert'])->name('ai-alerts.resolve');
    //reports
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::post('/chat/{id}/toggle-ai', [ChatController::class, 'toggleAi'])->name('chat.toggle-ai');
    Route::post('/orders', [OrderController::class, 'store'])->name('orders.store');
    Route::get('/api/products/search', [App\Http\Controllers\ProductController::class, 'search'])->name('api.products.search');

    Route::get('/api/delivery-users', [App\Http\Controllers\UserController::class, 'deliveryUsers'])->name('api.delivery.users');
    Route::post('/orders/{order}/assign-delivery', [OrderController::class, 'assignDelivery'])->name('orders.assignDelivery');
    Route::post('/internal/conversations/{conversation}/messages', [InternalChatController::class, 'store'])->name('internal.messages.store');
    Route::get('/internal-chat', [InternalChatController::class, 'index'])->name('internal-chat.index');
Route::get('/internal-chat/{id}', [InternalChatController::class, 'show'])->name('internal-chat.show');
// Métodos de pago
Route::put('/ai-settings/payment-methods/{id}', [AiSettingController::class, 'updatePaymentMethod'])->name('ai-settings.payment-methods.update');
Route::delete('/ai-settings/payment-methods/{id}', [AiSettingController::class, 'destroyPaymentMethod'])->name('ai-settings.payment-methods.destroy');
Route::match(['PUT', 'POST'], '/orders/{order}/payment', [OrderController::class, 'updatePayment'])->name('orders.updatePayment');
// Zonas de delivery
Route::put('/ai-settings/delivery-zones/{id}', [AiSettingController::class, 'updateDeliveryZone'])->name('ai-settings.delivery-zones.update');
Route::delete('/ai-settings/delivery-zones/{id}', [AiSettingController::class, 'destroyDeliveryZone'])->name('ai-settings.delivery-zones.destroy'); 
Route::get('/api/users/search', [App\Http\Controllers\UserController::class, 'searchUsers'])->name('api.users.search');
Route::post('/internal/conversations', [InternalChatController::class, 'storeConversation'])->name('internal.conversations.store');
Route::post('/chat/new-conversation', [ChatController::class, 'newConversation'])->name('chat.new-conversation');
    Route::get('/admin/products', [ProductController::class, 'index'])->name('admin.products.index');
    Route::post('/admin/products', [ProductController::class, 'store'])->name('admin.products.store');
    Route::put('/admin/products/{product}', [ProductController::class, 'update'])->name('admin.products.update');
    Route::delete('/admin/products/{product}', [ProductController::class, 'destroy'])->name('admin.products.destroy');
    Route::get('/api/reports/orders-by-seller/{user}', [ReportController::class, 'ordersBySeller'])->name('api.reports.ordersBySeller');
Route::get('/api/reports/orders-by-repartidor/{user}', [ReportController::class, 'ordersByRepartidor'])->name('api.reports.ordersByRepartidor');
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
Route::prefix('automations')->name('automations.')->group(function () {
    Route::get('/', [AutomationController::class, 'index'])->name('index');
    Route::post('/', [AutomationController::class, 'store'])->name('store');
    Route::put('/{automation}', [AutomationController::class, 'update'])->name('update');
    Route::delete('/{automation}', [AutomationController::class, 'destroy'])->name('destroy');
});

Route::post('/automations/{automation}/run', [AutomationController::class, 'run'])->name('automations.run');
    // Administración de comandos
    Route::prefix('admin')->name('admin.')->group(function () {
        Route::post('/quick-replies/links', [App\Http\Controllers\Admin\QuickReplyController::class, 'storeLink'])->name('quick-replies.links.store');
        Route::delete('/quick-replies/links/{id}', [App\Http\Controllers\Admin\QuickReplyController::class, 'destroyLink'])->name('quick-replies.links.destroy');
        Route::get('/quick-replies', [App\Http\Controllers\Admin\QuickReplyController::class, 'index'])->name('quick-replies.index');
        Route::post('/quick-replies/categories', [App\Http\Controllers\Admin\QuickReplyController::class, 'storeCategory'])->name('quick-replies.categories.store');
        Route::put('/quick-replies/categories/{id}', [App\Http\Controllers\Admin\QuickReplyController::class, 'updateCategory'])->name('quick-replies.categories.update');
        Route::delete('/quick-replies/categories/{id}', [App\Http\Controllers\Admin\QuickReplyController::class, 'destroyCategory'])->name('quick-replies.categories.destroy');
        Route::post('/quick-replies', [App\Http\Controllers\Admin\QuickReplyController::class, 'store'])->name('quick-replies.store');
        Route::put('/quick-replies/{id}', [App\Http\Controllers\Admin\QuickReplyController::class, 'update'])->name('quick-replies.update');
        Route::delete('/quick-replies/{id}', [App\Http\Controllers\Admin\QuickReplyController::class, 'destroy'])->name('quick-replies.destroy');
        Route::post('/quick-replies/files', [App\Http\Controllers\Admin\QuickReplyController::class, 'uploadFile'])->name('quick-replies.files.upload');
        Route::delete('/quick-replies/files/{id}', [App\Http\Controllers\Admin\QuickReplyController::class, 'destroyFile'])->name('quick-replies.files.destroy');
        Route::get('/tag-rules', [TagRuleController::class, 'index'])->name('tag-rules.index');
        Route::post('/tag-rules', [TagRuleController::class, 'store'])->name('tag-rules.store');
        Route::put('/tag-rules/{id}', [TagRuleController::class, 'update'])->name('tag-rules.update');
        Route::delete('/tag-rules/{id}', [TagRuleController::class, 'destroy'])->name('tag-rules.destroy');
    });

    // API para el popup del chat
    Route::get('/api/quick-replies', [App\Http\Controllers\Admin\QuickReplyController::class, 'listarParaChat']);
});

require __DIR__.'/auth.php';
