<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Lista que se baja sola de la web del proveedor todas las mañanas y queda en Revisar (comando listas:traer)
    public function up(): void
    {
        $falta = fn (string $tabla, string $col) => !Schema::hasColumn($tabla, $col);

        Schema::table('proveedores', function (Blueprint $t) use ($falta) {
            if ($falta('proveedores', 'lista_automatica')) $t->boolean('lista_automatica')->default(false);
            if ($falta('proveedores', 'lista_firma')) $t->string('lista_firma', 64)->nullable();         // contenido de la última lista: si no cambió no se arma otra carga
            if ($falta('proveedores', 'lista_revisada_at')) $t->timestamp('lista_revisada_at')->nullable();
            if ($falta('proveedores', 'lista_error')) $t->string('lista_error', 250)->nullable();
        });
        Schema::table('cargas', function (Blueprint $t) use ($falta) {
            if ($falta('cargas', 'automatica_at')) $t->timestamp('automatica_at')->nullable();           // cuándo la armó el sistema (null = la subió una persona)
        });
    }

    public function down(): void
    {
        Schema::table('proveedores', fn (Blueprint $t) => $t->dropColumn(['lista_automatica', 'lista_firma', 'lista_revisada_at', 'lista_error']));
        Schema::table('cargas', fn (Blueprint $t) => $t->dropColumn('automatica_at'));
    }
};
