<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

// withoutOverlapping evita que dos ejecuciones simultáneas envíen mensajes duplicados.
Schedule::command('flows:tick')->everyMinute()->withoutOverlapping();
Schedule::command('tags:inactive-contacts')->hourly()->withoutOverlapping();
Schedule::command('catalog:sync')->everyMinute()->withoutOverlapping();
Schedule::command('system:health')->everyFiveMinutes()->withoutOverlapping();
// La campana guarda 30 días de alertas.
Schedule::call(fn () => DB::table('notifications')->where('created_at', '<', now()->subDays(30))->delete())
    ->daily()->name('alerts:prune');
