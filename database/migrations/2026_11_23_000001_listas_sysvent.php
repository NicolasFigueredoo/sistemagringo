<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Listas Sysvent (Angel M. Beber): rubro / marca de cada renglón, precios en dólares o euros con cotización a mano.
    // Cada columna se agrega solo si falta: en la base del Odoo viejo esta migración había quedado aplicada a medias.
    public function up(): void
    {
        $falta = fn (string $tabla, string $col) => !Schema::hasColumn($tabla, $col);

        Schema::table('cargas', function (Blueprint $t) use ($falta) {
            if ($falta('cargas', 'formato')) $t->string('formato', 20)->nullable();             // null = columnas elegidas a mano | sysvent
            if ($falta('cargas', 'cotizacion_dolar')) $t->decimal('cotizacion_dolar', 14, 4)->nullable();
            if ($falta('cargas', 'cotizacion_euro')) $t->decimal('cotizacion_euro', 14, 4)->nullable();
        });
        Schema::table('carga_items', function (Blueprint $t) use ($falta) {
            if ($falta('carga_items', 'rubro')) $t->string('rubro', 120)->nullable();
            if ($falta('carga_items', 'moneda')) $t->string('moneda', 10)->nullable();               // null / ARS | USD | EUR
            if ($falta('carga_items', 'precio_origen')) $t->decimal('precio_origen', 16, 4)->nullable();   // precio en la moneda de la lista, antes de convertir
        });
        if (!Schema::hasIndex('carga_items', ['rubro'])) {
            Schema::table('carga_items', fn (Blueprint $t) => $t->index('rubro'));
        }
    }

    public function down(): void
    {
        Schema::table('carga_items', function (Blueprint $t) {
            $t->dropIndex(['rubro']);
            $t->dropColumn(['rubro', 'moneda', 'precio_origen']);
        });
        Schema::table('cargas', function (Blueprint $t) {
            $t->dropColumn(['formato', 'cotizacion_dolar', 'cotizacion_euro']);
        });
    }
};
