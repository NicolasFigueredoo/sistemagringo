<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OdooProducto extends Model
{
    protected $table = 'odoo_productos';
    public $incrementing = false;
    protected $guarded = [];
    protected $casts = ['en_pos' => 'boolean'];

    /** En el Punto de venta de Odoo (o todavía no se sabe: catálogo sin actualizar). */
    public function scopeEnPos($q)
    {
        return $q->where(fn ($w) => $w->whereNull('odoo_productos.en_pos')->orWhere('odoo_productos.en_pos', true));
    }
}
