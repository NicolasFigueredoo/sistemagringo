<?php

namespace App\Jobs;

use App\Models\Carga;
use App\Services\OtroOdoo;
use App\Support\Instancia;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Historial → "Pasar al otro Odoo": escribe en el otro Odoo el costo (y suma el stock, si es una factura)
 * de los productos que esta carga ya actualizó. Cada producto se busca en el otro Odoo por código de barras,
 * referencia o nombre idéntico; los que no aparecen se avisan. Lo ya pasado queda marcado: si se corta, se sigue.
 */
class PasarCarga implements ShouldQueue
{
    use Queueable;

    public int $timeout = 3600;
    public int $tries = 1;

    /** @param bool $fuenteViejo la carga es de la base del Odoo viejo (se pasa al nuevo) */
    public function __construct(public int $cargaId, public bool $fuenteViejo) {}

    public function handle(): void
    {
        ignore_user_abort(true);
        @set_time_limit(0);
        @ini_set('memory_limit', '2048M');
        // la carga vive en la base de su Odoo: desde ahí, "el otro" es el destino
        Instancia::usar($this->fuenteViejo);
        try {
            $carga = Carga::find($this->cargaId);
            if (!$carga) return;
            try {
                $resumen = self::pasar($carga);
                $carga->update(['otro_estado' => 'pasada', 'otro_resumen' => mb_substr($resumen, 0, 500), 'otro_at' => now()]);
            } catch (\Throwable $e) {
                report($e);
                $msg = trim(preg_replace('/\s+/', ' ', strip_tags($e->getMessage())));
                $carga->update(['otro_estado' => 'error', 'otro_resumen' => mb_substr('No se pudo pasar: ' . $msg . ' Tocá el botón de nuevo: sigue desde donde quedó.', 0, 500)]);
            }
        } finally {
            Instancia::inicio();
        }
    }

    /** Devuelve el resumen que se muestra en el historial. */
    public static function pasar(Carga $carga, ?OtroOdoo $otro = null): string
    {
        $otro ??= OtroOdoo::paraPasar() ?? throw new \RuntimeException('El ' . Instancia::nombreOtro() . ' no está configurado en el .env.');
        $items = $carga->items()->where('aplicado', true)->whereNotNull('odoo_product_id')->get();
        if ($items->isEmpty()) return 'No había productos actualizados para pasar.';

        $otro->vincular($carga, $items->reject(fn ($it) => $it->otro_aplicado)->values());
        $avisos = $otro->aplicar($items);

        $pasados = $items->filter(fn ($it) => $it->otro_aplicado);
        $noEstan = $items->filter(fn ($it) => !$it->otro_product_id);
        $fallas = $items->filter(fn ($it) => $it->otro_product_id && !$it->otro_aplicado);

        $partes = [number_format($pasados->count(), 0, ',', '.') . ' de ' . number_format($items->count(), 0, ',', '.') . ' productos pasados al ' . $otro->nombre()];
        if ($noEstan->isNotEmpty()) {
            $ej = $noEstan->take(3)->map(fn ($it) => $it->odoo_nombre ?: $it->nombre)->filter()->implode(', ');
            $partes[] = $noEstan->count() . ' no se encontraron ahí' . ($ej !== '' ? " (p. ej.: $ej)" : '');
        }
        if ($fallas->isNotEmpty()) {
            $partes[] = $fallas->count() . ' con error: ' . ($avisos[$fallas->first()->id] ?? 'sin detalle');
        }
        $stock = collect($avisos)->filter(fn ($a) => str_contains($a, 'Stock'))->count();
        if ($stock) $partes[] = "$stock sin sumar el stock";
        return implode(' · ', $partes) . '.';
    }
}
