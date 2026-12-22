<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Historial: "Pasar al otro Odoo" una carga ya aplicada (correr también con --database=sqlite_viejo)
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cargas', function (Blueprint $t) {
            $t->string('otro_estado')->nullable();          // pasando | pasada | error
            $t->string('otro_resumen', 500)->nullable();
            $t->timestamp('otro_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cargas', function (Blueprint $t) {
            $t->dropColumn(['otro_estado', 'otro_resumen', 'otro_at']);
        });
    }
};
