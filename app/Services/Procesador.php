<?php

namespace App\Services;

use App\Models\Carga;
use App\Models\CargaItem;
use App\Models\Categoria;
use App\Models\CodigoProveedor;
use App\Models\Mapeo;
use App\Models\OdooProducto;
use App\Models\Proveedor;
use App\Support\Instancia;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Prioridad para calcular cada precio:
 *   1. precio escrito a mano en la revisión
 *   2. % de la categoría de Odoo del producto (sección Categorías o bloque "Por categoría")
 *   3. % del proveedor / descuento general de la carga
 */
class Procesador
{
    public function __construct(private OdooClient $odoo) {}

    private ?OtroOdoo $otro = null;
    private bool $otroListo = false;

    /** Renglones de la última lista que no se tomaron: su producto está en Odoo pero no en el Punto de venta. */
    public int $fueraDePos = 0;

    /** El otro Odoo (viejo si se trabaja en el nuevo y al revés), o null si no está configurado. */
    public function otro(): ?OtroOdoo
    {
        if (!$this->otroListo) {
            $this->otro = OtroOdoo::crear();
            $this->otroListo = true;
        }
        return $this->otro;
    }

    /** Factura por foto: cada renglón se busca también en el otro Odoo (costo y stock en los dos). */
    public function vincularOtro(Carga $carga, ?array $soloItemIds = null): void
    {
        if (!$carga->es_factura || !$this->otro()) return;
        $q = $carga->items()->where('otro_aplicado', false);
        if ($soloItemIds) $q->whereIn('id', $soloItemIds);
        try {
            $this->otro()->vincular($carga, $q->get());
        } catch (\Throwable $e) {
            report($e);   // sin conexión con el otro Odoo: la carga sigue igual en este
        }
    }

    /** Baja categorías y productos de Odoo a las tablas locales. */
    public function sincronizarCatalogo(?callable $progreso = null): int
    {
        // categorías (respeta los % ya cargados)
        $cats = $this->odoo->searchRead('product.category', [], ['id', 'complete_name']);
        $ahora = now();
        $filas = array_map(fn ($c) => [
            'id' => $c['id'], 'nombre' => mb_substr($c['complete_name'] ?: '—', 0, 250), 'created_at' => $ahora, 'updated_at' => $ahora,
        ], $cats);
        foreach (array_chunk($filas, 500) as $chunk) {
            Categoria::upsert($chunk, ['id'], ['nombre', 'updated_at']);
        }

        $total = 0;
        $offset = 0;
        $lote = 2000;
        $vistos = [];

        do {
            $rows = $this->odoo->searchRead(
                'product.product',
                [['active', '=', true]],
                $this->odoo->camposProducto(),
                $offset,
                $lote
            );

            $datos = [];
            foreach ($rows as $p) {
                $vistos[] = $p['id'];
                $datos[] = [
                    'id'           => $p['id'],
                    'nombre'       => mb_substr($p['name'], 0, 250),
                    'nombre_norm'  => mb_substr(Matcher::normalizar($p['name']), 0, 250),
                    'barcode'      => $p['barcode'] ?: null,
                    'default_code' => $p['default_code'] ?: null,
                    'ncm'          => CatalogoLocal::ncm($p),
                    'en_pos'       => CatalogoLocal::enPos($p),
                    'costo'        => $p['standard_price'] ?? 0,
                    'precio'       => $p['list_price'] ?? 0,
                    'categ_id'     => is_array($p['categ_id']) ? $p['categ_id'][0] : null,   // many2one = [id, nombre]
                    'product_tmpl_id' => is_array($p['product_tmpl_id'] ?? null) ? $p['product_tmpl_id'][0] : null,
                    'created_at'   => $ahora,
                    'updated_at'   => $ahora,
                ];
            }
            DB::transaction(function () use ($datos) {
                foreach (array_chunk($datos, 500) as $chunk) {
                    OdooProducto::upsert($chunk, ['id'], ['nombre', 'nombre_norm', 'barcode', 'default_code', 'ncm', 'en_pos', 'costo', 'precio', 'categ_id', 'product_tmpl_id', 'updated_at']);
                }
            });

            $total += count($rows);
            $offset += $lote;
            if ($progreso) $progreso($total);
        } while (count($rows) === $lote);

        if ($vistos) {
            OdooProducto::whereNotIn('id', $vistos)->delete();
        }

        // los proveedores y sus códigos no deben frenar la sincronización del catálogo
        try {
            $this->sincronizarProveedores();
        } catch (\Throwable) {
        }
        try {
            $this->sincronizarCodigosProveedor();
        } catch (\Throwable $e) {
            report($e);
        }

        return $total;
    }

    /** Trae los proveedores de Odoo (una sola consulta), agrega los que falten y los vincula con su contacto. Devuelve cuántos agregó. */
    public function sincronizarProveedores(): int
    {
        $partners = $this->odoo->searchRead(
            'res.partner',
            [['supplier_rank', '>', 0], ['active', '=', true], ['parent_id', '=', false]],
            ['id', 'name']
        );

        $existentes = Proveedor::get(['id', 'nombre', 'odoo_partner_id'])->keyBy(fn ($p) => mb_strtolower(trim($p->nombre)));
        $ahora = now();
        $nuevos = [];
        DB::transaction(function () use ($partners, $existentes, $ahora, &$nuevos) {
            foreach ($partners as $p) {
                $nombre = trim((string) ($p['name'] ?? ''));
                $clave = mb_strtolower($nombre);
                if ($nombre === '') continue;
                if ($existentes->has($clave)) {
                    $prov = $existentes[$clave];
                    if ($prov && $prov->odoo_partner_id === null) $prov->update(['odoo_partner_id' => $p['id']]);
                    continue;
                }
                $existentes[$clave] = false;
                $nuevos[] = ['nombre' => mb_substr($nombre, 0, 250), 'odoo_partner_id' => $p['id'], 'created_at' => $ahora, 'updated_at' => $ahora];
            }
            foreach (array_chunk($nuevos, 500) as $chunk) {
                Proveedor::insert($chunk);
            }
        });
        return count($nuevos);
    }

    /** Baja los códigos que usa cada proveedor para cada producto (pestaña Compra del producto en Odoo). */
    public function sincronizarCodigosProveedor(): int
    {
        // un código cargado en la plantilla vale para todas sus variantes
        $variantes = OdooProducto::whereNotNull('product_tmpl_id')->get(['id', 'product_tmpl_id'])
            ->groupBy('product_tmpl_id')->map(fn ($g) => $g->pluck('id')->all());

        $filas = [];
        $offset = 0;
        $lote = 5000;
        do {
            $rows = $this->odoo->searchRead(
                'product.supplierinfo',
                [['product_code', '!=', false]],
                ['partner_id', 'product_code', 'product_id', 'product_tmpl_id'],
                $offset,
                $lote
            );
            foreach ($rows as $r) {
                $codigo = Matcher::codigoClave($r['product_code'] ?: null);
                if (!$codigo || !is_array($r['partner_id'])) continue;
                $ids = is_array($r['product_id']) ? [$r['product_id'][0]]
                    : (is_array($r['product_tmpl_id']) ? ($variantes[$r['product_tmpl_id'][0]] ?? []) : []);
                foreach ($ids as $id) {
                    $filas[] = ['partner_id' => $r['partner_id'][0], 'codigo' => mb_substr($codigo, 0, 250), 'product_id' => $id];
                }
            }
            $offset += $lote;
        } while (count($rows) === $lote);

        DB::transaction(function () use ($filas) {
            CodigoProveedor::query()->delete();
            foreach (array_chunk($filas, 500) as $chunk) {
                CodigoProveedor::insert($chunk);
            }
        });
        return count($filas);
    }

    /** Posibles códigos de un renglón fuera de las columnas elegidas: otras columnas y el principio de la descripción. */
    private static function codigosExtra(array $fila, array $columnas, ?string $nombre): array
    {
        $usadas = array_filter([$columnas['col_barcode'], $columnas['col_codigo'], $columnas['col_nombre'], $columnas['col_precio'], $columnas['col_cantidad'] ?? null], fn ($c) => $c !== null);
        $out = [];
        foreach ($fila as $i => $v) {
            $v = trim((string) $v);
            if (in_array($i, $usadas) || mb_strlen($v) < 3 || mb_strlen($v) > 30 || !preg_match('/\d/', $v)) continue;
            // cantidades y precios ("1", "12", "1.500,00") no son códigos
            if (preg_match('/^\d{1,3}([.,]\d{3})*([.,]\d{1,2})?$/', $v)) continue;
            if (preg_match('/^[\pL\d][\pL\d.\/ _-]*$/u', $v)) $out[] = $v;
        }
        // "ABC-12  45678 DESCRIPCION": el segundo código queda pegado a la descripción
        $palabras = preg_split('/\s+/', trim((string) $nombre));
        for ($n = 1; $n <= min(3, count($palabras) - 1); $n++) {
            $pre = implode(' ', array_slice($palabras, 0, $n));
            if (preg_match('/\d/', $pre)) $out[] = $pre;
        }
        return $out;
    }

    /**
     * Lee el archivo, busca cada producto y arma la carga para revisar.
     * @param array $columnas fila_inicio, col_barcode, col_codigo, col_nombre, col_precio
     */
    public function crearCarga(Proveedor $prov, string $ruta, string $ext, string $nombreArchivo, array $columnas, array $opciones): Carga
    {
        @set_time_limit(0);
        $filas = LectorLista::leer($ruta, $ext);

        // Sysvent (Angel M. Beber): rubros, código dentro de la descripción, precios en pesos, dólares o euros
        if (LectorSysvent::es($filas) && ($sv = LectorSysvent::columnas($filas))) {
            if (($columnas['col_precio'] ?? null) !== null) $sv['col_precio'] = (int) $columnas['col_precio'];   // ej. Pr.Neto
            $cot = ['USD' => (float) ($opciones['cotizacion_dolar'] ?? 0), 'EUR' => (float) ($opciones['cotizacion_euro'] ?? 0)];
            $renglones = array_map(function ($r) use ($cot) {
                $r['precio_origen'] = $r['precio'];
                // sin cotización queda el precio de la lista y el renglón sin marcar, hasta cargarla en la revisión
                if ($r['moneda'] !== 'ARS' && $cot[$r['moneda']] > 0 && $r['precio']) $r['precio'] = round($r['precio'] * $cot[$r['moneda']], 4);
                return $r;
            }, LectorSysvent::renglones($filas, $sv));
            return $this->armarCarga($prov, $renglones, ['archivo' => $nombreArchivo, 'formato' => 'sysvent',
                'marca' => LectorSysvent::marcaArchivo($nombreArchivo)] + $opciones);
        }

        $celda = fn (array $f, $col) => ($col === null || $col === '') ? null : ($f[(int) $col] ?? null);
        $inicio = max(1, (int) $columnas['fila_inicio']) - 1;
        $renglones = [];
        foreach (array_slice($filas, $inicio, null, true) as $i => $f) {
            $nombre = $celda($f, $columnas['col_nombre']);
            $renglones[] = [
                'fila'     => $i + 1,
                'barcode'  => $celda($f, $columnas['col_barcode']),
                'codigo'   => $celda($f, $columnas['col_codigo']),
                'nombre'   => $nombre,
                'precio'   => Precios::numero($celda($f, $columnas['col_precio']) ?? ''),
                'cantidad' => Precios::numero($celda($f, $columnas['col_cantidad'] ?? null) ?? ''),
                'unidad'   => isset($f[3]) && $columnas['col_precio'] == 4 ? (string) $f[3] : null,
                'extras'   => self::codigosExtra($f, $columnas, $nombre),
            ];
        }
        return $this->armarCarga($prov, $renglones, ['archivo' => $nombreArchivo] + $opciones);
    }

    /**
     * Carga desde una factura leída con LectorFactura: solo cambia el costo y suma el stock.
     * @param array $factura lo que devuelve LectorFactura::leer
     * @param string[] $fotos rutas guardadas (disco local) para verlas en la revisión
     */
    public function crearCargaFactura(Proveedor $prov, array $factura, array $fotos, bool $ivaIncluido, bool $agregarIva): Carga
    {
        @set_time_limit(0);
        $renglones = [];
        foreach ($factura['items'] as $i => $it) {
            // el código del proveedor a veces viene pegado a la descripción
            $renglones[] = $it + ['fila' => $i + 1, 'unidad' => null, 'extras' => self::codigosExtra([], self::SIN_COLUMNAS, $it['nombre'])];
        }
        $titulo = trim(implode(' ', array_filter(['Factura', $factura['numero'], $factura['fecha'] ? "del {$factura['fecha']}" : null])));

        return $this->armarCarga($prov, $renglones, [
            'archivo'      => $titulo === 'Factura' ? 'Factura (foto)' : $titulo,
            'tipo'         => 'factura',
            'fotos'        => $fotos,
            'descuento'    => (float) $factura['descuento_general'],
            'descuento_texto' => $factura['descuento_texto'] ?? null,
            'iva_incluido' => $ivaIncluido,
            'agregar_iva'  => $agregarIva,
            'sumar_iva'    => false,
            'redondeo'     => 0,
        ]);
    }

    private const SIN_COLUMNAS = ['col_barcode' => null, 'col_codigo' => null, 'col_nombre' => null, 'col_precio' => null];

    /**
     * Busca cada renglón en el catálogo y guarda la carga para revisar.
     * @param array $renglones fila, barcode, codigo, nombre, precio, cantidad, unidad, extras (otros posibles códigos)
     */
    private function armarCarga(Proveedor $prov, array $renglones, array $datosCarga): Carga
    {
        // catálogo entero + miles de renglones: más de 100 MB, y el límite del hosting puede ser 128
        @ini_set('memory_limit', '2048M');
        $mapeos = array_map('intval', Mapeo::where('proveedor_id', $prov->id)->pluck('odoo_product_id', 'clave')->all());
        // códigos del proveedor en Odoo; si no se sabe qué contacto de Odoo es, los de todos (hay que confirmarlos)
        $codigosProv = CodigoProveedor::query()->select('codigo', 'product_id')
            ->when($prov->odoo_partner_id, fn ($q) => $q->where('partner_id', $prov->odoo_partner_id))
            ->toBase()->get();
        // las listas solo toman productos del Punto de venta; las facturas, todos (hay que sumarles el stock igual)
        $esLista = ($datosCarga['tipo'] ?? 'lista') === 'lista';
        if ($esLista && !OdooProducto::enPos()->exists()) {
            throw new \RuntimeException('Ningún producto de Odoo está marcado como "Punto de venta": no hay nada para actualizar con la lista.');
        }
        $this->fueraDePos = 0;
        $armar = fn ($catalogo) => new Matcher(
            // costo y categoría: para cruzar por tipo + medida y desempatar por precio (la categoría suele decir la marca)
            $catalogo->leftJoin('categorias', 'categorias.id', '=', 'odoo_productos.categ_id')
                ->select('odoo_productos.id', 'odoo_productos.nombre', 'odoo_productos.barcode', 'odoo_productos.default_code', 'odoo_productos.ncm',
                    'odoo_productos.costo', 'categorias.nombre as categoria')
                ->toBase()->cursor(),
            $mapeos,
            $codigosProv,
            (bool) $prov->odoo_partner_id
        );
        $matcher = $armar($esLista ? OdooProducto::enPos() : OdooProducto::query());
        // los que están en Odoo pero no en el Punto de venta: su renglón se saltea, para que no aparezca como "no encontrado" y se cree repetido
        $matcherFuera = $esLista && OdooProducto::where('en_pos', false)->exists() ? $armar(OdooProducto::where('en_pos', false)) : null;

        $carga = DB::transaction(function () use ($prov, $renglones, $datosCarga, $matcher, $matcherFuera) {
            $carga = Carga::create([
                'proveedor_id' => $prov->id,
                'archivo'      => $datosCarga['archivo'],
                'tipo'         => $datosCarga['tipo'] ?? 'lista',
                'fotos'        => $datosCarga['fotos'] ?? null,
                'descuento'    => (float) $datosCarga['descuento'],
                'descuento_texto' => $datosCarga['descuento_texto'] ?? null,
                'iva_incluido' => (bool) $datosCarga['iva_incluido'],
                'agregar_iva'  => (bool) ($datosCarga['agregar_iva'] ?? false),
                'sumar_iva'    => (bool) $datosCarga['sumar_iva'],
                'redondeo'     => (int) $datosCarga['redondeo'],
                'formato'      => $datosCarga['formato'] ?? null,
                'cotizacion_dolar' => ($datosCarga['cotizacion_dolar'] ?? null) ?: null,
                'cotizacion_euro'  => ($datosCarga['cotizacion_euro'] ?? null) ?: null,
            ]);
            $sysvent = $carga->formato === 'sysvent';

            $items = [];
            foreach ($renglones as $r) {
                ['barcode' => $barcode, 'codigo' => $codigo, 'nombre' => $nombre, 'precio' => $precio, 'cantidad' => $cantidad] = $r;

                if (!$precio || $precio <= 0) continue;            // títulos, subtotales, etc.
                if (!$barcode && !$codigo && !$nombre) continue;

                $moneda = $r['moneda'] ?? null;
                $sinCotizacion = $moneda && $moneda !== 'ARS' && !(float) ($datosCarga[$moneda === 'USD' ? 'cotizacion_dolar' : 'cotizacion_euro'] ?? 0);
                // costo aproximado (descuento general, sin IVA) para comparar con el costo de Odoo
                $costo = $sinCotizacion ? null : Precios::costo((float) $precio, (float) $carga->descuento, (bool) $carga->iva_incluido, (bool) $carga->agregar_iva);
                $buscar = fn (Matcher $en) => $sysvent
                    ? $en->buscarSysvent((string) $codigo, $r['descripcion'], $r['fabricante'], $r['rubro'], $datosCarga['marca'] ?? null)
                    : $en->buscar($barcode, $codigo, $nombre, $r['extras'], $costo);
                $m = $buscar($matcher);
                if ($matcherFuera && in_array($m['match'], ['ninguno', 'parecido', 'nombre'], true)) {
                    $f = $buscar($matcherFuera)['match'];
                    // uno de nombre idéntico o de código a confirmar del Punto de venta solo cede ante una coincidencia segura de afuera
                    if (in_array($f, ['barcode', 'mapeo', 'codigo'], true) || ($f === 'nombre' && $m['match'] !== 'nombre')) {
                        $this->fueraDePos++;
                        continue;
                    }
                }

                $items[] = [
                    'carga_id'        => $carga->id,
                    'fila'            => $r['fila'],
                    'barcode'         => $barcode ? mb_substr($barcode, 0, 250) : null,
                    'codigo'          => $codigo ? mb_substr($codigo, 0, 250) : null,
                    'nombre'          => $nombre ? mb_substr($nombre, 0, 250) : null,
                    'unidad'          => $r['unidad'] ? mb_substr($r['unidad'], 0, 50) : null,
                    'precio_lista'    => $precio,
                    'cantidad'        => $cantidad > 0 ? $cantidad : null,
                    'descuento'       => $carga->descuento,
                    'costo_nuevo'     => 0,
                    'match'           => $m['match'],
                    'candidatos'      => json_encode($m['candidatos']),
                    'odoo_product_id' => $m['odoo_product_id'],
                    'odoo_nombre'     => $m['odoo_nombre'],
                    'margen'          => (float) $prov->margen,
                    'precio_nuevo'    => 0,
                    'seleccionado'    => in_array($m['match'], ['barcode', 'mapeo', 'codigo'], true) && !$sinCotizacion,
                    'rubro'           => isset($r['rubro']) ? mb_substr($r['rubro'], 0, 120) : null,
                    'moneda'          => $moneda,
                    'precio_origen'   => $r['precio_origen'] ?? null,
                    'motivo'          => isset($m['motivo']) ? mb_substr($m['motivo'], 0, 120) : null,
                    'puntaje'         => $m['puntaje'] ?? null,
                    'created_at'      => now(),
                    'updated_at'      => now(),
                ];
            }

            $items = $sysvent ? self::sinRepetidos($items) : self::unoPorProducto($items);
            foreach (array_chunk($items, 500) as $chunk) {
                CargaItem::insert($chunk);
            }
            return $carga;
        });

        // categoría de cada producto encontrado + cuentas
        $this->aplicarReglas($carga);
        $this->traerPreciosActuales($carga);
        $this->vincularOtro($carga);
        // costo que cambia más de 50%: casi siempre es un precio mal leído; queda sin marcar para revisarlo
        $carga->items()->where('costo_anterior', '>', 0)
            ->whereRaw('ABS(costo_nuevo / costo_anterior - 1) > ' . self::CAMBIO_SOSPECHOSO)
            ->update(['seleccionado' => false]);
        return $carga;
    }

    public const CAMBIO_SOSPECHOSO = 0.5;

    /**
     * Dos renglones de la lista que caen solos en el mismo producto ("P-3140-75" blister y "3140-75" suelto,
     * o un repuesto con el código del producto): ninguno es seguro, se confirman a mano.
     */
    private static function sinRepetidos(array $items): array
    {
        $porProducto = [];
        foreach ($items as $i => $it) {
            if ($it['match'] === 'codigo') $porProducto[$it['odoo_product_id']][] = $i;
        }
        foreach ($porProducto as $indices) {
            if (count($indices) < 2) continue;
            foreach ($indices as $i) {
                $items[$i]['match'] = 'nombre';
                $items[$i]['seleccionado'] = false;
            }
        }
        return $items;
    }

    /**
     * Dos renglones propuestos por tipo + medida para el mismo producto ("EZETA MAX MECHA A/RAP 1.00 MM" y
     * "EZETA MECHA A/RAP 1.00 MM" -> "mecha 1.00 mm acero rapido"): se lo queda el de más puntaje (el de precio
     * más parecido); el otro pasa a "elegir", con ese producto como primera opción. Con empate, los dos a elegir.
     */
    private static function unoPorProducto(array $items): array
    {
        $porProducto = [];
        foreach ($items as $i => $it) {
            if ($it['match'] === 'nombre' && $it['puntaje'] !== null) $porProducto[$it['odoo_product_id']][] = $i;
        }
        foreach ($porProducto as $indices) {
            if (count($indices) < 2) continue;
            usort($indices, fn ($a, $b) => $items[$b]['puntaje'] <=> $items[$a]['puntaje']);
            $ganador = $items[$indices[0]]['puntaje'] > $items[$indices[1]]['puntaje'] ? array_shift($indices) : null;
            foreach ($indices as $i) {
                $it = $items[$i];
                $propio = ['id' => $it['odoo_product_id'], 'nombre' => $it['odoo_nombre'], 'score' => $it['puntaje'] / 100,
                    'puntaje' => $it['puntaje'], 'motivo' => $it['motivo'] . ($ganador !== null ? ' (ya propuesto para otro renglón)' : '')];
                $items[$i] = array_merge($it, [
                    'match' => 'parecido', 'odoo_product_id' => null, 'odoo_nombre' => null, 'seleccionado' => false,
                    'candidatos' => json_encode(array_merge([$propio], json_decode($it['candidatos'], true) ?: [])),
                ]);
            }
        }
        return $items;
    }

    /** Cotización del dólar / euro de una lista Sysvent: convierte de nuevo los precios en esa moneda y rehace las cuentas. */
    public function cambiarCotizacion(Carga $carga, ?float $dolar, ?float $euro): int
    {
        $carga->update(['cotizacion_dolar' => $dolar ?: null, 'cotizacion_euro' => $euro ?: null]);
        $ids = [];
        DB::transaction(function () use ($carga, $dolar, $euro, &$ids) {
            foreach ($carga->items()->whereIn('moneda', ['USD', 'EUR'])->whereNotNull('precio_origen')->get() as $it) {
                $cot = $it->moneda === 'USD' ? $dolar : $euro;
                if (!$cot) continue;
                $it->update(['precio_lista' => round((float) $it->precio_origen * $cot, 4)]);
                $ids[] = $it->id;
            }
        });
        if ($ids) $this->aplicarReglas($carga, $ids);
        return count($ids);
    }

    /**
     * Arma una carga para revisar con los productos de la categoría (o de todas las que tienen ganancia, si $cat es null):
     * precio de venta = costo actual en Odoo + ganancia de su categoría. Sin IVA: 1000 de costo con 50% = 1500.
     * Los productos sin costo en Odoo se saltean. Devuelve [carga, salteados].
     */
    public function crearAjuste(?Categoria $cat = null, bool $sumarIva = false, int $redondeo = 0): array
    {
        @set_time_limit(0);
        $margenes = ($cat ? collect([$cat]) : Categoria::whereNotNull('margen')->get())->pluck('margen', 'id');
        $productos = OdooProducto::whereIn('categ_id', $margenes->keys())->orderBy('nombre')->get(['id', 'nombre', 'barcode', 'default_code', 'categ_id']);

        // costo y precio actuales, leídos de Odoo (el catálogo local puede estar viejo)
        $actual = [];
        foreach ($productos->chunk(2000) as $chunk) {
            foreach ($this->odoo->read('product.product', $chunk->pluck('id')->values()->all(), ['standard_price', 'list_price']) as $a) {
                $actual[$a['id']] = $a;
            }
        }

        $items = [];
        $salteados = 0;
        foreach ($productos as $p) {
            $a = $actual[$p->id] ?? null;
            $costo = round((float) ($a['standard_price'] ?? 0), 2);
            if (!$a || $costo <= 0) { $salteados++; continue; }   // sin costo: daría precio 0
            $margen = (float) $margenes[$p->categ_id];

            $items[] = [
                'fila'            => count($items) + 1,
                'barcode'         => $p->barcode,
                'codigo'          => $p->default_code,
                'nombre'          => $p->nombre,
                'precio_lista'    => $costo,
                'categoria_id'    => $p->categ_id,
                'descuento'       => 0,
                'costo_nuevo'     => $costo,
                'match'           => 'categoria',
                'candidatos'      => json_encode([]),
                'odoo_product_id' => $p->id,
                'odoo_nombre'     => $p->nombre,
                'costo_anterior'  => $a['standard_price'],
                'precio_anterior' => $a['list_price'],
                'margen'          => $margen,
                'precio_nuevo'    => Precios::venta($costo, $margen, $sumarIva, $redondeo),
                'seleccionado'    => true,
                'created_at'      => now(),
                'updated_at'      => now(),
            ];
        }

        $carga = DB::transaction(function () use ($cat, $margenes, $items, $sumarIva, $redondeo) {
            $carga = Carga::create([
                'proveedor_id' => null,
                'categoria_id' => $cat?->id,
                'archivo'      => $cat
                    ? 'Ganancia ' . ((float) $cat->margen + 0) . '% sobre el costo actual'
                    : "Ganancia de cada categoría sobre el costo actual ({$margenes->count()} categorías)",
                'descuento'    => 0,
                'iva_incluido' => false,
                'sumar_iva'    => $sumarIva,
                'redondeo'     => $redondeo,
            ]);
            foreach (array_chunk($items, 500) as $chunk) {
                CargaItem::insert(array_map(fn ($it) => $it + ['carga_id' => $carga->id], $chunk));
            }
            return $carga;
        });

        return [$carga, $salteados];
    }

    /**
     * Arma una carga para revisar que sube el costo de los productos de la categoría un $pct %.
     * Con $margen, la venta se recalcula: costo nuevo + $margen % (sin IVA). Sin $margen, la venta queda como está.
     * Los productos sin costo en Odoo se saltean. Devuelve [carga, salteados].
     */
    public function crearSubaCosto(Categoria $cat, float $pct, ?float $margen, int $redondeo = 0): array
    {
        @set_time_limit(0);
        $productos = OdooProducto::where('categ_id', $cat->id)->orderBy('nombre')->get(['id', 'nombre', 'barcode', 'default_code', 'categ_id']);

        // costo y precio actuales, leídos de Odoo (el catálogo local puede estar viejo)
        $actual = [];
        foreach ($productos->chunk(2000) as $chunk) {
            foreach ($this->odoo->read('product.product', $chunk->pluck('id')->values()->all(), ['standard_price', 'list_price']) as $a) {
                $actual[$a['id']] = $a;
            }
        }

        $items = [];
        $salteados = 0;
        foreach ($productos as $p) {
            $a = $actual[$p->id] ?? null;
            $costo = round((float) ($a['standard_price'] ?? 0), 2);
            if (!$a || $costo <= 0) { $salteados++; continue; }   // sin costo: no hay nada que subir
            $nuevo = round($costo * (1 + $pct / 100), 2);
            $precio = (float) $a['list_price'];

            $items[] = [
                'fila'            => count($items) + 1,
                'barcode'         => $p->barcode,
                'codigo'          => $p->default_code,
                'nombre'          => $p->nombre,
                'precio_lista'    => $nuevo,
                'categoria_id'    => $p->categ_id,
                'descuento'       => 0,
                'costo_nuevo'     => $nuevo,
                'costo_manual'    => true,   // el costo ya es el final: que nada lo recalcule
                'match'           => 'categoria',
                'candidatos'      => json_encode([]),
                'odoo_product_id' => $p->id,
                'odoo_nombre'     => $p->nombre,
                'costo_anterior'  => $a['standard_price'],
                'precio_anterior' => $precio,
                'margen'          => $margen ?? Precios::margenDesdePrecio($nuevo, $precio, false),
                'precio_nuevo'    => $margen !== null ? Precios::venta($nuevo, $margen, false, $redondeo) : $precio,
                'seleccionado'    => true,
                'created_at'      => now(),
                'updated_at'      => now(),
            ];
        }

        $txt = fn ($v) => rtrim(rtrim(number_format($v, 2, ',', ''), '0'), ',');
        $carga = DB::transaction(function () use ($cat, $pct, $margen, $redondeo, $items, $txt) {
            $carga = Carga::create([
                'proveedor_id' => null,
                'categoria_id' => $cat->id,
                'tipo'         => $margen !== null ? 'costo_venta' : 'costo',
                'archivo'      => 'Costo +' . $txt($pct) . '%' . ($margen !== null ? ' · venta = costo + ' . $txt($margen) . '%' : ' · la venta no cambia'),
                'descuento'    => 0,
                'iva_incluido' => false,
                'sumar_iva'    => false,
                'redondeo'     => $redondeo,
            ]);
            foreach (array_chunk($items, 500) as $chunk) {
                CargaItem::insert(array_map(fn ($it) => $it + ['carga_id' => $carga->id], $chunk));
            }
            return $carga;
        });

        return [$carga, $salteados];
    }

    /**
     * Campos que se escriben en Odoo: un ajuste solo cambia la venta; una lista o factura, solo el costo;
     * una suba de costo, el costo (y la venta si se eligió recalcularla).
     */
    private function camposOdoo(Carga $carga, $costo, $precio): array
    {
        if ($carga->es_suba_costo) {
            return ['standard_price' => (float) $costo] + ($carga->tipo === 'costo_venta' ? ['list_price' => (float) $precio] : []);
        }
        return $carga->es_ajuste ? ['list_price' => (float) $precio] : ['standard_price' => (float) $costo];
    }

    /**
     * Recalcula categoría, descuento, costo, margen y precio de los renglones (salvo precios escritos a mano).
     * @param int[]|null $soloItemIds
     */
    public function aplicarReglas(Carga $carga, ?array $soloItemIds = null): void
    {
        $prov = $carga->proveedor;
        $categorias = Categoria::all()->keyBy('id');

        $q = $carga->items();
        if ($soloItemIds) $q->whereIn('id', $soloItemIds);

        foreach ($q->get()->chunk(500) as $chunk) {
            $prodCat = OdooProducto::whereIn('id', $chunk->pluck('odoo_product_id')->filter()->unique())->pluck('categ_id', 'id');

            DB::transaction(function () use ($chunk, $prodCat, $categorias, $carga, $prov) {
                foreach ($chunk as $it) {
                    // producto a crear: la categoría elegida para crearlo
                    $catId = $it->odoo_product_id ? ($prodCat[$it->odoo_product_id] ?? null) : ($it->crear ? $it->crear_categ_id : null);
                    $cat = $catId ? $categorias->get($catId) : null;

                    // la factura ya trae el precio final: el descuento de la categoría es para las listas
                    $desc = $cat?->descuento !== null && !$carga->es_factura ? (float) $cat->descuento : (float) $carga->descuento;
                    $margen = $cat?->margen !== null ? (float) $cat->margen : (float) ($prov?->margen ?? $it->margen);
                    // costo escrito a mano en la revisión: no se recalcula
                    $costo = $it->costo_manual
                        ? (float) $it->costo_nuevo
                        : Precios::costo((float) $it->precio_lista, $desc, $carga->iva_incluido, $carga->agregar_iva);

                    $datos = ['categoria_id' => $catId, 'descuento' => $desc, 'costo_nuevo' => $costo];
                    if ($it->precio_manual) {
                        $datos['margen'] = Precios::margenDesdePrecio($costo, (float) $it->precio_nuevo, $carga->sumar_iva);
                    } else {
                        $datos['margen'] = $margen;
                        $datos['precio_nuevo'] = Precios::venta($costo, $margen, $carga->sumar_iva, $carga->redondeo);
                    }
                    $it->update($datos);
                }
            });
        }
    }

    /** Lee de Odoo el costo y precio actual de los productos encontrados (para comparar y para deshacer). */
    public function traerPreciosActuales(Carga $carga, ?array $soloItemIds = null): void
    {
        $q = $carga->items()->whereNotNull('odoo_product_id');
        if ($soloItemIds) $q->whereIn('id', $soloItemIds);
        $this->refrescarAnteriores($q->get());
    }

    private function refrescarAnteriores(Collection $items): void
    {
        foreach ($items->chunk(2000) as $chunk) {
            $ids = $chunk->pluck('odoo_product_id')->unique()->values()->all();
            $actual = collect($this->odoo->read('product.product', $ids, ['standard_price', 'list_price', 'qty_available']))->keyBy('id');
            DB::transaction(function () use ($chunk, $actual) {
                foreach ($chunk as $it) {
                    if ($a = $actual->get($it->odoo_product_id)) {
                        $it->update(['costo_anterior' => $a['standard_price'], 'precio_anterior' => $a['list_price'], 'stock_anterior' => $a['qty_available'] ?? null]);
                    }
                }
            });
        }
    }

    /**
     * El usuario eligió a mano el producto correcto.
     * @param string|null $guardarCodigo proveedor | referencia: al aplicar se escribe el código del renglón en Odoo
     */
    public function elegir(CargaItem $item, int $productoId, ?string $guardarCodigo = null): void
    {
        $p = OdooProducto::findOrFail($productoId);
        $item->update([
            'odoo_product_id' => $p->id,
            'odoo_nombre'     => $p->nombre,
            'match'           => 'manual',
            'seleccionado'    => true,
            'guardar_codigo'  => $item->codigo && in_array($guardarCodigo, ['proveedor', 'referencia'], true) ? $guardarCodigo : null,
            'crear'           => false, 'crear_nombre' => null, 'crear_categ_id' => null,
        ]);
        $this->aplicarReglas($item->carga, [$item->id]);
        $this->traerPreciosActuales($item->carga, [$item->id]);
        $this->vincularOtro($item->carga, [$item->id]);
    }

    /**
     * Marca el renglón para crear el producto al tocar "Actualizar en Odoo" (en facturas, en los dos Odoo).
     * Si ya está en este Odoo y falta en el otro, solo se crea en el otro.
     * @param string|null $guardarCodigo proveedor | referencia | '' (no guardar) | null (lo de siempre)
     */
    public function marcarCrear(CargaItem $item, ?string $nombre = null, ?int $categId = null, ?float $venta = null, ?string $guardarCodigo = null): void
    {
        $carga = $item->carga;
        $nuevo = !$item->odoo_product_id;
        $porDefecto = $carga->proveedor?->odoo_partner_id ? 'proveedor' : 'referencia';
        $guardar = match (true) {
            !$nuevo || !$item->codigo => $item->guardar_codigo,
            $guardarCodigo === ''     => null,
            in_array($guardarCodigo, ['proveedor', 'referencia'], true) => $guardarCodigo,
            default                   => $item->guardar_codigo ?? $porDefecto,
        };
        // solo existe en el otro Odoo: se crea acá con su nombre y su precio de venta
        $delOtro = $nuevo && $item->otro_product_id ? $this->otro()?->producto((int) $item->otro_product_id) : null;
        if ($delOtro && $venta === null && (float) $delOtro->precio > 0) $venta = (float) $delOtro->precio;
        $item->update([
            'crear'          => true,
            'crear_nombre'   => mb_substr(trim((string) ($nombre ?: $item->crear_nombre ?: $item->odoo_nombre ?: $delOtro?->nombre ?: $item->nombre)) ?: 'Producto sin nombre', 0, 250),
            'crear_categ_id' => $nuevo ? $categId : null,
            'match'          => $nuevo ? 'crear' : $item->match,
            'seleccionado'   => true,
            'guardar_codigo' => $guardar,
        ]);
        if (!$nuevo) return;
        $item->update(['precio_manual' => false]);
        $this->aplicarReglas($carga, [$item->id]);
        if ($venta !== null && $venta > 0 && abs($venta - (float) $item->fresh()->precio_nuevo) >= 0.01) {
            $this->cambiarPrecio($item->fresh(), $venta);
        }
    }

    public function cancelarCrear(CargaItem $item): void
    {
        $nuevo = $item->match === 'crear';
        $item->update(['crear' => false, 'crear_nombre' => null, 'crear_categ_id' => null] + ($nuevo
            ? ['match' => 'ninguno', 'seleccionado' => false, 'categoria_id' => null, 'guardar_codigo' => null, 'precio_manual' => false]
            : []));
    }

    /** Categoría probable para un producto nuevo: la que tiene en el otro Odoo, la del primer parecido, o la más común en esta carga. */
    public function categoriaSugerida(CargaItem $item): ?int
    {
        if ($item->otro_product_id && ($otro = $this->otro())) {
            $c = $otro->categoriaPropia($otro->producto((int) $item->otro_product_id)?->categ_id);
            if ($c) return $c;
        }
        $cand = $item->candidatos[0]['id'] ?? null;
        if ($cand && ($c = OdooProducto::where('id', $cand)->value('categ_id'))) return (int) $c;
        $c = $item->carga->items()->whereNotNull('categoria_id')->selectRaw('categoria_id, COUNT(*) as n')
            ->groupBy('categoria_id')->orderByDesc('n')->value('categoria_id');
        return $c ? (int) $c : null;
    }

    /** "No hacer nada": el renglón no se usa y al aplicar se recuerda para las próximas listas del proveedor. */
    public function ignorar(CargaItem $item): void
    {
        $item->update([
            'odoo_product_id' => null, 'odoo_nombre' => null, 'match' => 'ignorado', 'seleccionado' => false,
            'guardar_codigo' => null, 'costo_anterior' => null, 'precio_anterior' => null, 'stock_anterior' => null,
            'crear' => false, 'crear_nombre' => null, 'crear_categ_id' => null, 'otro_product_id' => null, 'otro_nombre' => null, 'otro_stock_anterior' => null,
        ]);
    }

    /** % masivo / IVA / redondeo. Con $margenMasivo pisa todo (también categorías y precios a mano). */
    public function recalcular(Carga $carga, ?float $margenMasivo = null): void
    {
        DB::transaction(function () use ($carga, $margenMasivo) {
            if ($margenMasivo === null) {
                // cambió el IVA o el redondeo: rehacer la cuenta con el % que ya tiene cada fila
                foreach ($carga->items()->get() as $it) {
                    if ($it->precio_manual) {
                        $it->update(['margen' => Precios::margenDesdePrecio((float) $it->costo_nuevo, (float) $it->precio_nuevo, $carga->sumar_iva)]);
                    } else {
                        $it->update(['precio_nuevo' => Precios::venta((float) $it->costo_nuevo, (float) $it->margen, $carga->sumar_iva, $carga->redondeo)]);
                    }
                }
                return;
            }
            $carga->items()->update(['precio_manual' => false]);
            foreach ($carga->items()->get() as $it) {
                $it->update([
                    'margen'       => $margenMasivo,
                    'precio_nuevo' => Precios::venta((float) $it->costo_nuevo, $margenMasivo, $carga->sumar_iva, $carga->redondeo),
                ]);
            }
        });
    }

    /**
     * Aplica ganancia y/o descuento a todos los renglones de una categoría en esta carga.
     * Si $guardar = true, queda guardado en la categoría para las próximas cargas.
     */
    public function aplicarCategoria(Carga $carga, int $categoriaId, ?float $margen, ?float $descuento, bool $guardar, ?string $descuentoTexto = null): int
    {
        if ($guardar) {
            Categoria::where('id', $categoriaId)->update(['margen' => $margen, 'descuento' => $descuento, 'descuento_texto' => $descuentoTexto]);
        }

        $items = $carga->items()->where('categoria_id', $categoriaId)->get();
        DB::transaction(function () use ($carga, $items, $margen, $descuento) {
            foreach ($items as $it) {
                $desc = $descuento ?? (float) $it->descuento;
                $costo = $it->costo_manual
                    ? (float) $it->costo_nuevo
                    : Precios::costo((float) $it->precio_lista, $desc, $carga->iva_incluido, $carga->agregar_iva);
                $m = $margen ?? (float) $it->margen;
                $it->update([
                    'descuento'     => $desc,
                    'costo_nuevo'   => $costo,
                    'margen'        => $m,
                    'precio_nuevo'  => Precios::venta($costo, $m, $carga->sumar_iva, $carga->redondeo),
                    'precio_manual' => false,
                ]);
            }
        });
        return $items->count();
    }

    public function cambiarMargen(CargaItem $it, float $margen): void
    {
        $c = $it->carga;
        $it->update([
            'margen'        => $margen,
            'precio_nuevo'  => Precios::venta((float) $it->costo_nuevo, $margen, $c->sumar_iva, $c->redondeo),
            'precio_manual' => false,
        ]);
    }

    /** Costo escrito a mano: se mantiene aunque cambien el descuento o el IVA, y la venta se recalcula desde él. */
    public function cambiarCosto(CargaItem $it, float $costo): void
    {
        $c = $it->carga;
        $costo = round($costo, 2);
        $datos = ['costo_nuevo' => $costo, 'costo_manual' => true];
        if ($it->precio_manual) {
            $datos['margen'] = Precios::margenDesdePrecio($costo, (float) $it->precio_nuevo, $c->sumar_iva);
        } else {
            $datos['precio_nuevo'] = Precios::venta($costo, (float) $it->margen, $c->sumar_iva, $c->redondeo);
        }
        $it->update($datos);
    }

    public function cambiarPrecio(CargaItem $it, float $precio): void
    {
        $it->update([
            'precio_nuevo'  => round($precio, 2),
            'margen'        => Precios::margenDesdePrecio((float) $it->costo_nuevo, $precio, $it->carga->sumar_iva),
            'precio_manual' => true,
        ]);
    }

    /** Escribe en Odoo de una sola vez (consola). En la pantalla se hace por tandas con iniciarAplicacion + aplicarTanda. Devuelve [ok, errores]. */
    public function aplicar(Carga $carga): array
    {
        @set_time_limit(0);
        $this->iniciarAplicacion($carga);
        while ($this->aplicarTanda($carga) > 0);
        $carga->refresh();
        return [$carga->progreso_hecho - $carga->progreso_errores, $carga->progreso_errores];
    }

    private function pendientes(Carga $carga)
    {
        return $carga->items()->where('seleccionado', true)->where('aplicado', false)
            ->where(fn ($q) => $q->whereNotNull('odoo_product_id')->orWhere('crear', true));
    }

    /** Deja la carga "aplicando" con el total a procesar. Las tandas las corre el job AplicarCarga. Devuelve el total. */
    public function iniciarAplicacion(Carga $carga): int
    {
        $this->pendientes($carga)->update(['error' => null]);   // los que fallaron antes se reintentan
        $total = $this->pendientes($carga)->count();
        $carga->update(['estado' => 'aplicando', 'progreso_total' => $total, 'progreso_hecho' => 0, 'progreso_errores' => 0]);
        return $total;
    }

    /**
     * Escribe en Odoo la próxima tanda y la marca como aplicada enseguida: si el proceso se corta,
     * lo ya escrito queda registrado y se sigue desde ahí. Devuelve cuántos procesó (0 = terminó).
     */
    public function aplicarTanda(Carga $carga, int $tamano = 50): int
    {
        @set_time_limit(0);
        // los que dieron error en esta pasada quedan con el mensaje y no se vuelven a tomar
        $base = fn () => $this->pendientes($carga)->whereNull('error')->orderBy('id');
        // los que hay que crear van primero y en tandas chicas (cada uno son varios pedidos a los dos Odoo)
        $items = $base()->where('crear', true)->limit(10)->get();
        if ($items->isEmpty()) $items = $base()->limit($tamano)->get();
        if ($items->isEmpty()) {
            $this->terminarAplicacion($carga);
            return 0;
        }
        $todos = $items;

        [$erroresCrear, $avisosCrear] = [[], []];
        $aCrear = $items->filter(fn ($it) => $it->crear);
        if ($aCrear->isNotEmpty()) {
            // listas: solo en el Odoo nuevo; facturas: en los dos
            $otro = $carga->es_factura ? $this->otro() : null;
            [$erroresCrear, $avisosCrear] = (new CreadorProductos($this->odoo, $otro))->crear($carga, $aCrear);
            $items = $items->reject(fn ($it) => isset($erroresCrear[$it->id]))->values();
        }

        // refrescar "anterior" justo antes de escribir, para que Deshacer sea exacto
        $this->refrescarAnteriores($items);

        $campos = $items->mapWithKeys(fn ($it) => [$it->id => $this->camposOdoo($carga, $it->costo_nuevo, $it->precio_nuevo)])->all();
        // los que en Odoo ya tienen esos valores no hace falta escribirlos
        $aEscribir = $items->reject(fn ($it) => (!isset($campos[$it->id]['list_price']) || self::igual($it->precio_anterior, $campos[$it->id]['list_price']))
            && (!isset($campos[$it->id]['standard_price']) || self::igual($it->costo_anterior, $campos[$it->id]['standard_price'])));
        $errores = $this->escribir($aEscribir, $campos);
        // códigos elegidos al asociar a mano (solo de los que se actualizaron bien)
        $erroresCodigo = $this->guardarCodigos($carga, $items->filter(fn ($it) => $it->guardar_codigo && !isset($errores[$it->id])));

        // factura: el costo y el stock también en el otro Odoo
        $avisosOtro = [];
        if ($carga->es_factura && $this->otro()) {
            try {
                $avisosOtro = $this->otro()->aplicar($items->reject(fn ($it) => isset($errores[$it->id]))->values());
            } catch (\Throwable $e) {
                foreach ($items as $it) $avisosOtro[$it->id] = $this->otro()->nombre() . ': ' . $e->getMessage();
            }
        }

        // stock que ingresa: se suma solo a los que se actualizaron bien
        $conStock = $items->filter(fn ($it) => !isset($errores[$it->id]) && (float) $it->cantidad > 0 && !$it->stock_aplicado)->keyBy('id');
        $erroresStock = $conStock->isEmpty() ? [] : $this->odoo->sumarStock(
            $conStock->groupBy('odoo_product_id')->map(fn ($g) => (float) $g->sum('cantidad'))->all()
        );

        $errores += $erroresCrear;
        DB::transaction(function () use ($carga, $todos, $campos, $errores, $conStock, $erroresStock, $erroresCodigo, $avisosCrear, $avisosOtro) {
            foreach ($todos as $it) {
                if (isset($errores[$it->id])) {
                    $it->update(['error' => mb_substr($errores[$it->id], 0, 250)]);
                    continue;
                }
                // el precio quedó; si el stock falló se avisa en el renglón
                $errStock = $conStock->has($it->id) ? ($erroresStock[$it->odoo_product_id] ?? null) : null;
                $aviso = implode(' · ', array_filter([$errStock, $erroresCodigo[$it->id] ?? null, $avisosCrear[$it->id] ?? null, $avisosOtro[$it->id] ?? null]));
                $it->update([
                    'aplicado'       => true,
                    'stock_aplicado' => $it->stock_aplicado || ($conStock->has($it->id) && !$errStock),
                    'guardar_codigo' => isset($erroresCodigo[$it->id]) ? $it->guardar_codigo : null,
                    'error'          => $aviso !== '' ? mb_substr($aviso, 0, 250) : null,
                ]);
                self::actualizarLocal($it->odoo_product_id, $campos[$it->id]);

                // si lo confirmó una persona, recordarlo para la próxima
                // Sysvent: también los encontrados por código, así la próxima lista sale por el código interno de Beber
                if (in_array($it->match, ['manual', 'nombre', 'creado'], true) || ($carga->formato === 'sysvent' && $it->match === 'codigo')) {
                    foreach (Matcher::claves($it->barcode, $it->codigo, $it->nombre) as $clave) {
                        Mapeo::updateOrCreate(
                            ['proveedor_id' => $carga->proveedor_id, 'clave' => mb_substr($clave, 0, 250)],
                            ['odoo_product_id' => $it->odoo_product_id]
                        );
                    }
                }
            }
            $carga->update([
                'progreso_hecho'   => $carga->progreso_hecho + $todos->count(),
                'progreso_errores' => $carga->progreso_errores + count($errores),
            ]);
        });

        return $todos->count();
    }

    private function terminarAplicacion(Carga $carga): void
    {
        DB::transaction(function () use ($carga) {
            // "no hacer nada" también se recuerda
            foreach ($carga->items()->where('match', 'ignorado')->get() as $it) {
                foreach (Matcher::claves($it->barcode, $it->codigo, $it->nombre) as $clave) {
                    Mapeo::updateOrCreate(
                        ['proveedor_id' => $carga->proveedor_id, 'clave' => mb_substr($clave, 0, 250)],
                        ['odoo_product_id' => Matcher::IGNORAR]
                    );
                }
            }
            $carga->update(['estado' => 'aplicada', 'aplicada_at' => now()]);
        });
    }

    /**
     * Escribe en Odoo el código de la lista en el producto elegido a mano:
     *   proveedor  -> código del proveedor en la pestaña Compra (product.supplierinfo), con el costo como precio
     *   referencia -> referencia interna del producto (default_code)
     * Devuelve [item_id => error].
     */
    private function guardarCodigos(Carga $carga, Collection $items): array
    {
        $partner = $carga->proveedor?->odoo_partner_id;
        $plantillas = OdooProducto::whereIn('id', $items->pluck('odoo_product_id'))->pluck('product_tmpl_id', 'id');
        $errores = [];
        foreach ($items as $it) {
            $pid = (int) $it->odoo_product_id;
            try {
                if ($it->guardar_codigo === 'referencia') {
                    $this->odoo->write('product.product', [$pid], ['default_code' => $it->codigo]);
                    OdooProducto::where('id', $pid)->update(['default_code' => $it->codigo]);
                    continue;
                }
                if (!$partner) throw new \RuntimeException('el proveedor no está vinculado a un contacto de Odoo');
                $tmpl = $plantillas[$pid] ?? null;
                $valores = ['product_code' => $it->codigo, 'price' => (float) $it->costo_nuevo];
                $existente = $this->odoo->searchRead('product.supplierinfo', [
                    ['partner_id', '=', $partner], '|', ['product_id', '=', $pid], '&', ['product_id', '=', false], ['product_tmpl_id', '=', $tmpl],
                ], ['id'], 0, 1)[0]['id'] ?? null;
                if ($existente) {
                    $this->odoo->write('product.supplierinfo', [$existente], $valores);
                } else {
                    $this->odoo->call('product.supplierinfo', 'create', [$valores + ['partner_id' => $partner, 'product_tmpl_id' => $tmpl, 'product_id' => $pid]]);
                }
                if ($k = Matcher::codigoClave($it->codigo)) {
                    CodigoProveedor::insert(['partner_id' => $partner, 'codigo' => mb_substr($k, 0, 250), 'product_id' => $pid]);
                }
            } catch (\Throwable $e) {
                $errores[$it->id] = 'Código: ' . $e->getMessage();
            }
        }
        return $errores;
    }

    /** Vuelve a poner en Odoo los precios que había antes de esta carga. */
    public function deshacer(Carga $carga): int
    {
        @set_time_limit(0);
        $items = $carga->items()->where('aplicado', true)->whereNotNull('costo_anterior')->whereNotNull('precio_anterior')->get();
        $campos = $items->mapWithKeys(fn ($it) => [$it->id => $this->camposOdoo($carga, $it->costo_anterior, $it->precio_anterior)])->all();
        $errores = $this->escribir($items, $campos);

        // lo que se escribió en el otro Odoo (factura en los dos, o "Pasar al otro Odoo" del historial) también vuelve atrás
        $enOtro = $carga->items()->where(fn ($q) => $q->where('otro_aplicado', true)->orWhere('otro_stock_aplicado', true))->exists();
        $otro = $enOtro ? ($this->otro() ?? OtroOdoo::paraPasar()) : null;
        if ($otro) {
            try {
                $errores += array_map(fn ($e) => $otro->nombre() . ': ' . $e, $otro->deshacer($carga));
            } catch (\Throwable $e) {
                $errores[0] = $otro->nombre() . ': ' . $e->getMessage();
            }
        }

        $conStock = $carga->items()->where('stock_aplicado', true)->whereNotNull('odoo_product_id')->get();
        $erroresStock = $conStock->isEmpty() ? [] : $this->odoo->sumarStock(
            $conStock->groupBy('odoo_product_id')->map(fn ($g) => -(float) $g->sum('cantidad'))->all()
        );
        $errores += $conStock->filter(fn ($it) => isset($erroresStock[$it->odoo_product_id]))
            ->mapWithKeys(fn ($it) => [$it->id => $erroresStock[$it->odoo_product_id]])->all();

        DB::transaction(function () use ($carga, $items, $campos, $errores, $conStock) {
            foreach ($conStock as $it) {
                if (!isset($errores[$it->id])) $it->update(['stock_aplicado' => false]);
            }
            foreach ($items as $it) {
                if (isset($errores[$it->id])) continue;   // sigue aplicado: se puede volver a intentar
                self::actualizarLocal($it->odoo_product_id, $campos[$it->id]);
                $it->update(['aplicado' => false]);
            }
            if (!$errores) $carga->update(['estado' => 'deshecha', 'deshecha_at' => now()]);
        });
        if ($errores) {
            throw new \RuntimeException(count($errores) . ' productos no se pudieron volver atrás (tocá Deshacer de nuevo): ' . reset($errores));
        }
        return $items->count();
    }

    /**
     * Escribe en Odoo varios productos a la vez: junta los que llevan los mismos valores en un solo pedido
     * y manda varios pedidos en paralelo. Devuelve [item_id => mensaje de error].
     * @param array<int,array> $campos item_id => valores a escribir
     */
    private function escribir(Collection $items, array $campos): array
    {
        $grupos = $items->groupBy(fn ($it) => json_encode($campos[$it->id]))->values();
        $fallas = $this->odoo->writeMany('product.product', $grupos->map(fn ($g) => [
            $g->pluck('odoo_product_id')->unique()->values()->all(), $campos[$g->first()->id],
        ])->all());

        // Odoo rechaza el grupo entero si falla uno: esos se reintentan de a uno
        $sueltos = collect(array_keys($fallas))->flatMap(fn ($k) => $grupos[$k])->values();
        $errores = $this->odoo->writeMany('product.product', $sueltos->map(fn ($it) => [[$it->odoo_product_id], $campos[$it->id]])->all());

        $out = [];
        foreach ($errores as $k => $msg) $out[$sueltos[$k]->id] = $msg;
        return $out;
    }

    private static function actualizarLocal(int $productoId, array $campos): void
    {
        OdooProducto::where('id', $productoId)->update(array_filter(
            ['costo' => $campos['standard_price'] ?? null, 'precio' => $campos['list_price'] ?? null],
            fn ($v) => $v !== null
        ));
    }

    private static function igual($a, $b): bool
    {
        return $a !== null && abs((float) $a - (float) $b) < 0.005;
    }
}
