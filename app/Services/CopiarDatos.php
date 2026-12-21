<?php

namespace App\Services;

use App\Support\Instancia;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Última parte de "Sincronizar todo": lo que no es el producto en sí, para empezar en el Odoo nuevo sin cargar todo de vuelta.
 *  En Odoo:          contactos de proveedores y sus códigos por producto (pestaña Compra). Solo agrega los que faltan.
 *  En la base local: configuración de cada proveedor (columnas, descuento, IVA, dirección de la lista),
 *                    asociaciones hechas a mano y % de cada categoría.
 * Se usa con los dos catálogos locales ya guardados. Nunca escribe en el Odoo viejo.
 */
class CopiarDatos
{
    private const VIEJO = 'sqlite_viejo';

    /** Columnas de proveedores propias de cada base. */
    private const NO_COPIAR = ['id', 'nombre', 'odoo_partner_id', 'lista_firma', 'lista_revisada_at', 'lista_error', 'created_at', 'updated_at'];

    private string $local;   // base local del Odoo nuevo
    private array $errores = [];

    /** @param array<int,int> $pares id de producto en el viejo => id en el nuevo */
    public function __construct(private OdooClient $viejo, private OdooClient $nuevo, private array $pares)
    {
        $this->local = Instancia::conexionPrincipal();
    }

    /** @return array{proveedores:int, codigos:int, asociaciones:int, errores:array<int,string>} */
    public function ejecutar(): array
    {
        $r = ['proveedores' => 0, 'codigos' => 0, 'asociaciones' => 0];
        // cada parte por separado: si una falla, las demás se copian igual
        $this->parte('los proveedores de Odoo', function () use (&$r) {
            $r['codigos'] = $this->codigosProveedor($this->contactos());
        });
        $this->parte('la configuración de los proveedores', function () use (&$r) {
            // proveedores y códigos del Odoo nuevo a su base local (Procesador usa la conexión por defecto: la del nuevo)
            $proc = new Procesador($this->nuevo);
            $proc->sincronizarProveedores();
            $proc->sincronizarCodigosProveedor();
        });
        $this->parte('las asociaciones', function () use (&$r) {
            $ids = $this->proveedores();
            $r['proveedores'] = count($ids);
            $r['asociaciones'] = $this->asociaciones($ids);
        });
        $this->parte('los % de las categorías', fn () => $this->porcentajes());
        return $r + ['errores' => $this->errores];
    }

    private function parte(string $que, callable $f): void
    {
        try {
            $f();
        } catch (\Throwable $e) {
            report($e);
            $this->errores[] = "No se pudieron copiar $que: " . $e->getMessage();
        }
    }

    private static function clave(?string $nombre): string
    {
        return mb_strtolower(trim((string) $nombre));
    }

    // ---------------------------------------------------------------- en Odoo

    /** Crea en el nuevo los contactos de proveedores que faltan (por nombre). Devuelve id viejo => id nuevo. */
    private function contactos(): array
    {
        $campos = ['name', 'supplier_rank', 'is_company', 'phone', 'email', 'street', 'city', 'zip'];
        $campos = array_values(array_intersect($this->viejo->camposExistentes('res.partner', $campos), $this->nuevo->camposExistentes('res.partner', $campos)));

        // los marcados como proveedor y también los que solo figuran en la pestaña Compra de algún producto
        $conCodigo = [];
        foreach ($this->viejo->searchReadTodo('product.supplierinfo', [], ['partner_id']) as $s) {
            if (is_array($s['partner_id'])) $conCodigo[$s['partner_id'][0]] = true;
        }
        $deViejo = $this->viejo->searchRead('res.partner', ['&', ['active', '=', true], '|', '&', ['supplier_rank', '>', 0], ['parent_id', '=', false],
            ['id', 'in', array_keys($conCodigo)]], $campos);

        $enNuevo = [];
        foreach ($this->nuevo->searchReadTodo('res.partner', [['active', '=', true]], ['name', 'supplier_rank']) as $p) {
            $k = self::clave($p['name'] ?: '');
            // con nombres repetidos se prefiere el que ya es proveedor
            if ($k !== '' && (!isset($enNuevo[$k]) || ($p['supplier_rank'] > 0 && !$enNuevo[$k]['supplier_rank']))) $enNuevo[$k] = $p;
        }

        $map = [];
        foreach ($deViejo as $p) {
            $k = self::clave($p['name'] ?: '');
            if ($k === '') continue;
            $rank = max(1, (int) ($p['supplier_rank'] ?? 0));
            try {
                if (!isset($enNuevo[$k])) {
                    $valores = array_filter(array_intersect_key($p, array_flip($campos)), fn ($v) => $v !== false && $v !== null && $v !== '');
                    $id = $this->nuevo->crear('res.partner', [['supplier_rank' => $rank] + $valores])[0];
                    $enNuevo[$k] = ['id' => $id, 'supplier_rank' => $rank];
                } elseif (!$enNuevo[$k]['supplier_rank']) {
                    $this->nuevo->write('res.partner', [$enNuevo[$k]['id']], ['supplier_rank' => $rank]);
                    $enNuevo[$k]['supplier_rank'] = $rank;
                }
                $map[$p['id']] = $enNuevo[$k]['id'];
            } catch (\Throwable $e) {
                $this->errores[] = "Proveedor «{$p['name']}»: " . $e->getMessage();
            }
        }
        return $map;
    }

    /** Códigos y precios de compra por proveedor (product.supplierinfo) que no están en el nuevo. Devuelve cuántos creó. */
    private function codigosProveedor(array $contactos): int
    {
        // producto plantilla del viejo => del nuevo, por los productos emparejados
        $tmplNuevo = DB::connection($this->local)->table('odoo_productos')->pluck('product_tmpl_id', 'id')->all();
        $tmpl = [];
        foreach (DB::connection(self::VIEJO)->table('odoo_productos')->pluck('product_tmpl_id', 'id') as $vid => $t) {
            $n = $tmplNuevo[$this->pares[$vid] ?? 0] ?? null;
            if ($t && $n) $tmpl[$t] ??= (int) $n;
        }

        $clave = fn (int $partner, int $t, $codigo) => $partner . '|' . $t . '|' . (Matcher::codigoClave($codigo ?: null) ?? '');
        $hay = [];
        foreach ($this->nuevo->searchReadTodo('product.supplierinfo', [], ['partner_id', 'product_tmpl_id', 'product_code']) as $s) {
            if (is_array($s['partner_id']) && is_array($s['product_tmpl_id'])) $hay[$clave($s['partner_id'][0], $s['product_tmpl_id'][0], $s['product_code'])] = true;
        }

        $crear = [];
        foreach ($this->viejo->searchReadTodo('product.supplierinfo', [], ['partner_id', 'product_tmpl_id', 'product_id', 'product_code', 'product_name', 'price', 'min_qty', 'delay', 'currency_id']) as $s) {
            $partner = is_array($s['partner_id']) ? ($contactos[$s['partner_id'][0]] ?? null) : null;
            $variante = is_array($s['product_id']) ? ($this->pares[$s['product_id'][0]] ?? null) : null;
            $t = $variante ? ($tmplNuevo[$variante] ?? null) : (is_array($s['product_tmpl_id']) ? ($tmpl[$s['product_tmpl_id'][0]] ?? null) : null);
            if (!$partner || !$t) continue;
            $k = $clave($partner, (int) $t, $s['product_code']);
            if (isset($hay[$k])) continue;
            $hay[$k] = true;
            $pesos = !is_array($s['currency_id']) || strtoupper((string) $s['currency_id'][1]) === 'ARS';
            $crear[] = array_filter([
                'partner_id'      => $partner,
                'product_tmpl_id' => (int) $t,
                'product_id'      => $variante,
                'product_code'    => $s['product_code'] ?: null,
                'product_name'    => $s['product_name'] ?: null,
                // en otra moneda no se copia el precio: en el nuevo quedaría como si fueran pesos
                'price'           => $pesos ? (float) $s['price'] : 0.0,
                'min_qty'         => (float) $s['min_qty'],
                'delay'           => (int) $s['delay'],
            ], fn ($v) => $v !== null);
        }

        $n = 0;
        $fallas = 0;
        foreach (array_chunk($crear, 200) as $lote) {
            try {
                $n += count($this->nuevo->crear('product.supplierinfo', $lote));
            } catch (\Throwable) {
                // falló el lote entero: de a uno para salvar el resto
                foreach ($lote as $v) {
                    try {
                        $n += count($this->nuevo->crear('product.supplierinfo', [$v]));
                    } catch (\Throwable $e) {
                        if (++$fallas <= 5) $this->errores[] = 'Código de proveedor ' . ($v['product_code'] ?? '') . ': ' . $e->getMessage();
                    }
                }
            }
        }
        if ($fallas > 5) $this->errores[] = "Códigos de proveedor que no se pudieron copiar: $fallas en total.";
        return $n;
    }

    // ---------------------------------------------------------------- en la base local

    /** Configuración de cada proveedor, por nombre. Devuelve id local viejo => id local nuevo. */
    private function proveedores(): array
    {
        $db = DB::connection($this->local);
        $columnas = array_flip(array_diff(array_intersect(
            Schema::connection(self::VIEJO)->getColumnListing('proveedores'),
            Schema::connection($this->local)->getColumnListing('proveedores')
        ), self::NO_COPIAR));

        $ids = [];
        $db->transaction(function () use ($db, $columnas, &$ids) {
            $hay = [];
            foreach ($db->table('proveedores')->orderBy('id')->get(['id', 'nombre']) as $p) $hay[self::clave($p->nombre)] ??= $p->id;
            foreach (DB::connection(self::VIEJO)->table('proveedores')->orderBy('id')->get() as $p) {
                $k = self::clave($p->nombre);
                $datos = array_intersect_key((array) $p, $columnas) + ['updated_at' => now()];
                if (isset($hay[$k])) $db->table('proveedores')->where('id', $hay[$k])->update($datos);
                else $hay[$k] = $db->table('proveedores')->insertGetId($datos + ['nombre' => $p->nombre, 'created_at' => now()]);
                $ids[$p->id] = $hay[$k];
            }
        });
        return $ids;
    }

    /** Asociaciones "este código de la lista es este producto" (y las marcadas para no hacer nada). */
    private function asociaciones(array $proveedores): int
    {
        $filas = [];
        foreach (DB::connection(self::VIEJO)->table('mapeos')->get() as $m) {
            $prov = $proveedores[$m->proveedor_id] ?? null;
            $prod = (int) $m->odoo_product_id === Matcher::IGNORAR ? Matcher::IGNORAR : ($this->pares[$m->odoo_product_id] ?? null);
            if (!$prov || $prod === null) continue;
            $filas[$prov . '|' . $m->clave] = ['proveedor_id' => $prov, 'clave' => $m->clave, 'odoo_product_id' => $prod, 'created_at' => now(), 'updated_at' => now()];
        }
        $db = DB::connection($this->local);
        $db->transaction(function () use ($db, $filas) {
            foreach (array_chunk($filas, 500) as $chunk) {
                $db->table('mapeos')->upsert($chunk, ['proveedor_id', 'clave'], ['odoo_product_id', 'updated_at']);
            }
        });
        return count($filas);
    }

    /** % de ganancia y descuento de cada categoría, por nombre completo. */
    private function porcentajes(): void
    {
        $db = DB::connection($this->local);
        $viejas = [];
        foreach (DB::connection(self::VIEJO)->table('categorias')->get() as $c) $viejas[CatalogoLocal::claveCategoria($c->nombre)] = $c;
        $db->transaction(function () use ($db, $viejas) {
            foreach ($db->table('categorias')->get(['id', 'nombre']) as $c) {
                $v = $viejas[CatalogoLocal::claveCategoria($c->nombre)] ?? null;
                if ($v && ($v->margen !== null || $v->descuento !== null)) {
                    $db->table('categorias')->where('id', $c->id)->update(['margen' => $v->margen, 'descuento' => $v->descuento]);
                }
            }
        });
    }
}
