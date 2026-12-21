<?php

use Illuminate\Support\Facades\Schedule;

// Catálogo de Odoo al día todas las mañanas (requiere el cron de Laravel: * * * * * php artisan schedule:run)
Schedule::command('odoo:sincronizar')->dailyAt('06:00');

// Listas que se bajan solas de la web del proveedor: quedan en Revisar. A las 9:30 de Argentina: Zalazar publica la suya cerca de las 9
Schedule::command('listas:traer')->dailyAt('09:30')->timezone('America/Argentina/Buenos_Aires');
