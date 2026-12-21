<?php

namespace App\Console\Commands;

use App\Models\Proveedor;
use App\Services\ListaAutomatica;
use App\Support\Instancia;
use Illuminate\Console\Command;

class TraerListas extends Command
{
    protected $signature = 'listas:traer {proveedor? : solo este proveedor (parte del nombre)} {--forzar : arma la carga aunque la lista no haya cambiado}';
    protected $description = 'Baja las listas de los proveedores marcados como automáticos y las deja en Revisar (no escribe en Odoo)';

    public function handle(): int
    {
        Instancia::inicio();   // el Odoo con el que se trabaja (ODOO_TRABAJAR_EN)
        $this->line('Trabajando con: ' . Instancia::nombreEste());

        $provs = Proveedor::where('lista_automatica', true)
            ->when($this->argument('proveedor'), fn ($q, $n) => $q->where('nombre', 'like', "%$n%"))->get();
        if ($provs->isEmpty()) $this->line('No hay proveedores con lista automática.');

        $fallas = 0;
        foreach ($provs as $p) {
            try {
                $carga = ListaAutomatica::traer($p, (bool) $this->option('forzar'));
                $this->info("{$p->nombre}: " . ($carga ? "lista nueva, {$carga->items()->count()} renglones para revisar." : 'la lista no cambió.'));
            } catch (\Throwable $e) {
                report($e);
                $fallas++;
                $this->error("{$p->nombre}: {$e->getMessage()}");
            }
        }
        return $fallas ? self::FAILURE : self::SUCCESS;
    }
}
