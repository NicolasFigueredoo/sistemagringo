<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // NCM de Odoo (l10n_ar_ncm_code): se usa como segundo código del producto, cuando la referencia interna no lo encuentra.
    public function up(): void
    {
        if (Schema::hasColumn('odoo_productos', 'ncm')) return;
        Schema::table('odoo_productos', function (Blueprint $t) {
            $t->string('ncm')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('odoo_productos', function (Blueprint $t) {
            $t->dropIndex(['ncm']);
            $t->dropColumn('ncm');
        });
    }
};
