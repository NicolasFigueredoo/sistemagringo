<?php

namespace App\Providers;

use App\Http\Middleware\OdooViejo;
use App\Support\Instancia;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // las pantallas trabajan contra el Odoo de ODOO_TRABAJAR_EN; en la consola (migrate, la cola) cada comando elige el suyo
        if (!$this->app->runningInConsole()) Instancia::inicio();
        // los pedidos de Livewire de una pantalla /viejo también van contra el Odoo viejo
        Livewire::addPersistentMiddleware([OdooViejo::class]);
    }
}
