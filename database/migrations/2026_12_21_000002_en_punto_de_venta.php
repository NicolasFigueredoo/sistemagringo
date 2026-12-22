<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // "Punto de venta" del producto en Odoo (available_in_pos): las listas solo toman estos productos.
    // null = todavía no se sabe (falta actualizar el catálogo, o ese Odoo no tiene el módulo): se toma igual.
    public function up(): void
    {
        if (Schema::hasColumn('odoo_productos', 'en_pos')) return;
        Schema::table('odoo_productos', fn (Blueprint $t) => $t->boolean('en_pos')->nullable());
    }

    public function down(): void
    {
        Schema::table('odoo_productos', fn (Blueprint $t) => $t->dropColumn('en_pos'));
    }
};
