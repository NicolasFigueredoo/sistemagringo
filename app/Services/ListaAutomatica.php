<?php

namespace App\Services;

use App\Models\Carga;
use App\Models\OdooProducto;
use App\Models\Proveedor;
use RuntimeException;

/**
 * Baja la lista de un proveedor de su web y, si cambió, la deja armada en Revisar.
 * Usa las columnas, el descuento y el IVA que quedaron guardados de la última carga hecha a mano.
 * No escribe en Odoo: eso lo hace una persona desde la revisión.
 */
class ListaAutomatica
{
    /** Devuelve la carga nueva, o null si la lista no cambió desde la última vez. */
    public static function traer(Proveedor $prov, bool $forzar = false): ?Carga
    {
        $archivo = null;
        try {
            if (!$prov->lista_url) throw new RuntimeException('Falta la dirección de la lista.');
            if ($prov->col_precio === null) throw new RuntimeException('Primero hay que cargar la lista una vez a mano, para guardar las columnas, el descuento y el IVA.');
            if (OdooProducto::count() === 0) throw new RuntimeException('Falta bajar el catálogo de Odoo.');

            $archivo = DescargaLista::bajar($prov->lista_url);
            $firma = self::firma($archivo['ruta'], $archivo['ext']);
            $carga = $forzar || $firma !== $prov->lista_firma ? self::armar($prov, $archivo) : null;
            $prov->update(['lista_firma' => $firma, 'lista_revisada_at' => now(), 'lista_error' => null]);
            return $carga;
        } catch (\Throwable $e) {
            // la firma queda como estaba: mañana se vuelve a intentar
            $prov->update(['lista_revisada_at' => now(), 'lista_error' => mb_substr($e->getMessage(), 0, 250)]);
            throw $e;
        } finally {
            if ($archivo) @unlink($archivo['ruta']);
        }
    }

    /**
     * Identifica el contenido de la lista. En Excel y CSV se miran las celdas y no el archivo:
     * hay webs que lo generan de nuevo todos los días (con otra fecha adentro) aunque no cambie ningún precio.
     */
    public static function firma(string $ruta, string $ext): string
    {
        return strtolower($ext) === 'pdf' ? sha1_file($ruta) : sha1(json_encode(LectorLista::leer($ruta, $ext), JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private static function armar(Proveedor $prov, array $archivo): Carga
    {
        $cols = $prov->only(['fila_inicio', 'col_barcode', 'col_codigo', 'col_nombre', 'col_precio', 'col_cantidad']);
        $ultima = (int) Carga::max('id');
        try {
            $carga = (new Procesador(OdooClient::desdeConfig()))->crearCarga($prov, $archivo['ruta'], $archivo['ext'], $archivo['nombre'], $cols, [
                'descuento'       => (float) $prov->descuento,
                'descuento_texto' => $prov->descuento_texto,
                'iva_incluido'    => (bool) $prov->iva_incluido,
                'sumar_iva'       => true,
                'redondeo'        => 0,
            ]);
        } catch (\Throwable $e) {
            // si Odoo no contesta a mitad de camino, la carga ya está guardada pero incompleta: no se deja en el Historial
            Carga::where('proveedor_id', $prov->id)->where('id', '>', $ultima)->where('archivo', $archivo['nombre'])->get()->each->delete();
            throw $e;
        }
        if ($carga->items()->count() === 0) {
            $carga->delete();
            throw new RuntimeException('No se encontró ningún renglón con precio: puede que hayan cambiado las columnas de la lista.');
        }

        // la automática anterior que nadie tocó ya no sirve: se reemplaza por esta
        Carga::where('proveedor_id', $prov->id)->where('estado', 'revision')->whereNotNull('automatica_at')->where('id', '!=', $carga->id)
            ->get()->reject(fn (Carga $c) => self::tocada($c))->each->delete();

        $carga->update(['automatica_at' => now()]);
        return $carga;
    }

    /** Alguien ya cambió algo en la revisión. */
    private static function tocada(Carga $c): bool
    {
        $desde = $c->automatica_at->copy()->addSeconds(2);
        return $c->updated_at > $desde || $c->items()->where('updated_at', '>', $desde)->exists();
    }
}
