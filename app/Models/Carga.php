<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Carga extends Model
{
    protected $guarded = [];
    protected $casts = [
        'iva_incluido' => 'boolean',
        'sumar_iva'    => 'boolean',
        'agregar_iva'  => 'boolean',
        'fotos'        => 'array',
        'aplicada_at'  => 'datetime',
        'deshecha_at'  => 'datetime',
        'automatica_at' => 'datetime',
        'otro_at'      => 'datetime',
    ];

    public function proveedor() { return $this->belongsTo(Proveedor::class); }
    public function items() { return $this->hasMany(CargaItem::class); }
    public function categoria() { return $this->belongsTo(Categoria::class); }

    /** Ajuste (de una categoría o general): recalcula la venta desde el costo actual, no viene de una lista de proveedor */
    public function getEsAjusteAttribute(): bool
    {
        return $this->proveedor_id === null;
    }

    /** Factura leída por foto: solo actualiza el costo y suma el stock, la venta no se toca */
    public function getEsFacturaAttribute(): bool
    {
        return $this->tipo === 'factura';
    }

    /** Suba de costo de una categoría (%): "costo" solo cambia el costo; "costo_venta" también recalcula la venta */
    public function getEsSubaCostoAttribute(): bool
    {
        return in_array($this->tipo, ['costo', 'costo_venta'], true);
    }

    /** Lista o factura de un proveedor, o suba de costo sin tocar la venta: solo actualiza el costo (y el stock) */
    public function getSoloCostoAttribute(): bool
    {
        return !$this->es_ajuste || $this->tipo === 'costo';
    }

    public function getTituloAttribute(): string
    {
        return match (true) {
            $this->es_suba_costo         => 'Suba de costo: ' . ($this->categoria?->nombre ?? '—'),
            $this->categoria_id !== null => 'Ajuste de categoría: ' . ($this->categoria?->nombre ?? '—'),
            $this->es_ajuste             => 'Reajuste general',
            default                      => $this->proveedor?->nombre ?? '—',
        };
    }
}
