<?php

namespace App\Console\Commands;

use App\Services\OdooClient;
use App\Services\Procesador;
use App\Support\Instancia;
use Illuminate\Console\Command;

class SincronizarOdoo extends Command
{
    protected $signature = 'odoo:sincronizar {--viejo : el Odoo viejo} {--nuevo : el Odoo nuevo}';
    protected $description = 'Baja el catálogo de productos de Odoo a la base local (sin opciones: el Odoo con el que se trabaja, ODOO_TRABAJAR_EN)';

    public function handle(): int
    {
        Instancia::usar(match (true) {
            (bool) $this->option('viejo') => true,
            (bool) $this->option('nuevo') => false,
            default                       => Instancia::trabajaEnViejo(),
        });
        $this->line('Odoo: ' . Instancia::nombreEste() . ' (' . config('odoo.url') . ')');
        $n = (new Procesador(OdooClient::desdeConfig()))->sincronizarCatalogo(
            fn ($total) => $this->line("  $total productos...")
        );
        $this->info("Catálogo sincronizado: $n productos.");
        return self::SUCCESS;
    }
}
