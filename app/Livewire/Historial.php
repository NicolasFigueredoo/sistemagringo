<?php

namespace App\Livewire;

use App\Jobs\PasarCarga;
use App\Models\Carga;
use App\Services\OdooClient;
use App\Services\Procesador;
use App\Support\Instancia;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
#[Title('Historial')]
class Historial extends Component
{
    use WithPagination;

    private const POR_PAGINA = 20;
    /** "Pasando…" sin terminar en este tiempo: el servidor cortó el proceso, se puede volver a tocar. */
    private const PASAR_VENCE_MIN = 15;

    public ?string $mensaje = null;
    public ?string $error = null;

    public function deshacer(int $id): void
    {
        $carga = Carga::findOrFail($id);
        if ($carga->estado !== 'aplicada') return;

        try {
            $n = (new Procesador(OdooClient::desdeConfig()))->deshacer($carga);
            $this->mensaje = "Listo: se volvieron $n productos al precio anterior.";
            $this->error = null;
        } catch (\Throwable $e) {
            report($e);
            $this->error = 'No se pudo deshacer: ' . $e->getMessage();
        }
    }

    public function eliminar(int $id): void
    {
        $carga = Carga::findOrFail($id);
        if ($carga->estado === 'revision') $carga->delete();   // solo borradores
    }

    /**
     * Pasa al otro Odoo una carga ya aplicada: el costo (y el stock de las facturas) de los productos que actualizó.
     * @param string $base viejo | nuevo: la base donde está la carga
     */
    public function pasar(int $id, string $base): void
    {
        [$this->mensaje, $this->error] = [null, null];
        if (!in_array($base, ['viejo', 'nuevo'], true)) return;
        $carga = Carga::on(self::conexion($base === 'viejo'))->find($id);
        if (!$carga) return;
        if (!self::sePuedePasar($carga)) {
            $this->error = 'Solo se pueden pasar listas, facturas y subas de costo ya aplicadas.';
            return;
        }
        if (self::pasando($carga)) {
            $this->error = 'Esa carga ya se está pasando: esperá a que termine.';
            return;
        }
        $carga->update(['otro_estado' => 'pasando', 'otro_resumen' => null, 'otro_at' => now()]);
        // en el hosting corre dentro del mismo pedido, después de responder (como "Sincronizar todo")
        dispatch(new PasarCarga($carga->id, $base === 'viejo'))->afterResponse();
        $this->mensaje = 'Pasando «' . $carga->titulo . '» al ' . Instancia::nombre($base !== 'viejo') . '. Cuando termine vas a ver el resultado en la carga.';
    }

    /** Las ajustes de venta no: solo lo que cambia el costo, que es lo que se sabe pasar (con el stock de las facturas). */
    public static function sePuedePasar(Carga $c): bool
    {
        return $c->estado === 'aplicada' && $c->solo_costo;
    }

    public static function pasando(Carga $c): bool
    {
        return $c->otro_estado === 'pasando' && $c->otro_at && $c->otro_at->gt(now()->subMinutes(self::PASAR_VENCE_MIN));
    }

    private static function conexion(bool $viejo): string
    {
        return $viejo ? 'sqlite_viejo' : Instancia::conexionPrincipal();
    }

    public function render()
    {
        $actualViejo = Instancia::esViejo();
        // las cargas de los dos Odoo juntas, de la más nueva a la más vieja (cada Odoo tiene su base)
        $bases = [$actualViejo];
        if (Instancia::otroConfigurado()) $bases[] = !$actualViejo;

        $pagina = max(1, (int) $this->getPage());
        $filas = collect();
        $total = 0;
        foreach ($bases as $viejo) {
            $q = Carga::on(self::conexion($viejo))->with('proveedor', 'categoria')
                ->withCount([
                    'items',
                    'items as aplicados_count' => fn ($q) => $q->where('aplicado', true),
                    'items as en_otro_count'   => fn ($q) => $q->where('aplicado', true)->where('otro_aplicado', true),
                ]);
            $total += (clone $q)->count();
            foreach ($q->latest()->latest('id')->limit($pagina * self::POR_PAGINA)->get() as $c) {
                $filas->push(['carga' => $c, 'viejo' => $viejo, 'propia' => $viejo === $actualViejo]);
            }
        }
        $filas = $filas->sortByDesc(fn ($f) => $f['carga']->created_at->getTimestamp())->values()
            ->slice(($pagina - 1) * self::POR_PAGINA, self::POR_PAGINA)->values();

        $cargas = new LengthAwarePaginator($filas, $total, self::POR_PAGINA, $pagina, ['path' => request()->url(), 'pageName' => 'page']);
        $hayPasando = $filas->contains(fn ($f) => self::pasando($f['carga']));

        return view('livewire.historial', ['cargas' => $cargas, 'hayPasando' => $hayPasando, 'hayOtro' => count($bases) > 1]);
    }
}
