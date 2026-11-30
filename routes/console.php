<?php

use Illuminate\Support\Facades\Schedule;

// withoutOverlapping evita que dos ejecuciones simultáneas envíen mensajes duplicados.
Schedule::command('automations:process')->everyMinute()->withoutOverlapping();
Schedule::command('tags:inactive-contacts')->hourly()->withoutOverlapping();
