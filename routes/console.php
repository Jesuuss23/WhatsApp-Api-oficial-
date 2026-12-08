<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

// withoutOverlapping evita que dos ejecuciones simultáneas envíen mensajes duplicados.
Schedule::command('system:heartbeat')->everyMinute();
Schedule::command('flows:tick')->everyMinute()->withoutOverlapping();
Schedule::command('tags:inactive-contacts')->hourly()->withoutOverlapping();
Schedule::command('catalog:sync')->everyMinute()->withoutOverlapping();
Schedule::command('messaging:tick')->everyMinute()->withoutOverlapping(10);
Schedule::command('orders:tick')->everyMinute()->withoutOverlapping(10);
Schedule::command('chats:route')->everyMinute()->withoutOverlapping(5);
// Números personales recién actualizados o conectados: avisos de Evolution e historial de chats.
Schedule::command('personal-whatsapp:sync-webhooks --pending')->everyTenMinutes()->withoutOverlapping(10);
Schedule::command('telephony:purge-recordings')->dailyAt('04:00')->timezone('America/Lima')->withoutOverlapping(60);
Schedule::command('whatsapp:sync-templates')->dailyAt('05:00')->timezone('America/Lima');
Schedule::command('system:health')->everyFiveMinutes()->withoutOverlapping();

// Copia de seguridad diaria y prueba de restauración mensual (hora de Lima).
Schedule::command('system:backup')->dailyAt('03:00')->timezone('America/Lima')->withoutOverlapping(120);
Schedule::command('system:backup --verify')->monthlyOn(1, '04:00')->timezone('America/Lima')->withoutOverlapping(120);

// Conservación de datos según lo configurado en Sistema (0 = no se borra nada).
Schedule::command('system:prune-data')->dailyAt('03:30')->timezone('America/Lima')->withoutOverlapping();

// La campana guarda 30 días de alertas; el registro de errores y de envíos de pedidos, 90.
Schedule::call(fn () => DB::table('notifications')->where('created_at', '<', now()->subDays(30))->delete())
    ->daily()->name('alerts:prune');
Schedule::call(fn () => DB::table('order_sync_deliveries')->where('created_at', '<', now()->subDays(90))->delete())
    ->daily()->name('order-sync:prune');
Schedule::call(fn () => DB::table('error_reports')->where('last_seen_at', '<', now()->subDays(90))->delete())
    ->daily()->name('errors:prune');

// Google Contacts: nombres editados o contactos borrados en Google vuelven al CRM.
Schedule::job(new \App\Jobs\PullGoogleContactsJob)->everyFifteenMinutes()->name('google-contacts:pull')
    ->when(fn () => \App\Models\GoogleContactsSetting::active());

// Resúmenes diarios de chats y métricas por operador del día anterior.
Schedule::job(new \App\Jobs\SummarizeDailyChatsJob)->dailyAt('00:15')->timezone('America/Lima')->name('audit:daily-summaries');
