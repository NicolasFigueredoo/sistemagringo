<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Cruce por tipo + medida + precio (Atributos): por qué se propuso el producto y con qué puntaje (0 a 100).
    public function up(): void
    {
        Schema::table('carga_items', function (Blueprint $t) {
            if (!Schema::hasColumn('carga_items', 'motivo')) $t->string('motivo', 120)->nullable();           // "tipo + medida + precio"
            if (!Schema::hasColumn('carga_items', 'puntaje')) $t->unsignedTinyInteger('puntaje')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('carga_items', function (Blueprint $t) {
            $t->dropColumn(['motivo', 'puntaje']);
        });
    }
};
