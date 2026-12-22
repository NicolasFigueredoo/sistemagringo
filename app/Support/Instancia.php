<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Odoo nuevo (todo el sistema) u Odoo viejo (solo facturas por foto, pantallas /viejo).
 * El viejo tiene su propia base local (catálogo, proveedores, cargas) y su propia conexión a Odoo;
 * usuarios, sesión, cola y caché son siempre los de la base principal.
 */
class Instancia
{
    private static ?array $original = null;

    public static function usar(bool $viejo): void
    {
        // la primera vez se guarda la configuración del Odoo nuevo para poder volver (el proceso de la cola atiende a los dos)
        self::$original ??= ['db' => config('database.default'), 'odoo' => config('odoo')];
        $principal = self::$original['db'];

        config([
            'database.principal'                     => $principal,
            'session.connection'                     => config('session.connection') ?: $principal,
            'queue.connections.database.connection'  => $principal,
            'cache.stores.database.connection'       => $principal,
            'cache.stores.database.lock_connection'  => $principal,
        ]);
        $odoo = self::$original['odoo'];
        config(['odoo' => $viejo ? array_merge($odoo, $odoo['viejo'], ['es_viejo' => true]) : $odoo + ['es_viejo' => false]]);
        DB::setDefaultConnection($viejo ? 'sqlite_viejo' : $principal);
    }

    /**
     * Las pantallas de siempre trabajan contra el Odoo viejo. Manda lo elegido con el selector de arriba
     * (guardado en un archivo, así lo ven también la cola y las tareas programadas); si nunca se eligió, ODOO_TRABAJAR_EN.
     */
    public static function trabajaEnViejo(): bool
    {
        $f = self::archivoEleccion();
        if (is_file($f)) {
            $v = trim((string) @file_get_contents($f));
            if ($v === 'viejo' || $v === 'nuevo') return $v === 'viejo';
        }
        return (self::base()['trabajar_en'] ?? 'viejo') === 'viejo';
    }

    /** Selector de arriba: deja elegido para todos con qué Odoo se trabaja. */
    public static function elegir(bool $viejo): void
    {
        $f = self::archivoEleccion();
        if (!is_dir(dirname($f))) mkdir(dirname($f), 0775, true);
        file_put_contents($f, $viejo ? 'viejo' : 'nuevo', LOCK_EX);
    }

    private static function archivoEleccion(): string
    {
        return storage_path('app/odoo_trabajar_en.txt');
    }

    /** Deja elegido el Odoo con el que se trabaja (el de ODOO_TRABAJAR_EN). */
    public static function inicio(): void
    {
        self::usar(self::trabajaEnViejo());
    }

    /** Se está usando el Odoo viejo y su base local (por ODOO_TRABAJAR_EN o por estar en una pantalla /viejo). */
    public static function esViejo(): bool
    {
        return (bool) config('odoo.es_viejo', false);
    }

    /** Pantallas /viejo (facturas en los dos Odoo): su menú y sus rutas "viejo.*". */
    public static function pantallaViejo(): bool
    {
        return (bool) config('odoo.pantalla_viejo', false);
    }

    public static function marcarPantallaViejo(): void
    {
        config(['odoo.pantalla_viejo' => true]);
    }

    /** Configuración del Odoo nuevo tal como vino del .env (aunque ahora se esté usando el viejo). */
    private static function base(): array
    {
        return self::$original['odoo'] ?? config('odoo');
    }

    /** Conexión del Odoo NUEVO (ferreteriatiogringo): el del sistema principal. */
    public static function configPrincipal(): array
    {
        $o = self::base();
        unset($o['viejo']);
        return $o;
    }

    /** Conexión del Odoo VIEJO (ferreteria-tio-gringo): el de las pantallas /viejo. */
    public static function configSecundario(): array
    {
        return self::base()['viejo'] + ['stock_location_id' => null];
    }

    /** Base local del Odoo nuevo (la del viejo es siempre "sqlite_viejo"). */
    public static function conexionPrincipal(): string
    {
        return self::$original['db'] ?? config('database.principal') ?? config('database.default');
    }

    /** El otro Odoo está configurado (usuario y API key) y tiene su base local. */
    public static function hayOtro(): bool
    {
        return !self::nuevoPausado() && self::otroConfigurado();
    }

    /** El otro Odoo tiene usuario, API key y base local, aunque las pantallas /viejo estén en pausa (Historial → pasar al otro). */
    public static function otroConfigurado(): bool
    {
        $c = self::configOtro();
        if (empty($c['user']) || empty($c['api_key'])) return false;
        $db = config('database.connections.' . self::conexionOtra() . '.database');
        return $db && is_file($db);
    }

    /** El sistema nuevo (pantallas /viejo, el otro Odoo) está en pausa: no se ve ni se usa. */
    public static function nuevoPausado(): bool
    {
        return (bool) config('odoo.nuevo_pausado', true);
    }

    /** url, db, user, api_key y stock_location_id del otro Odoo. */
    public static function configOtro(): array
    {
        $o = self::base();
        return self::esViejo() ? $o : $o['viejo'] + ['stock_location_id' => null];
    }

    /** Conexión a la base local del otro Odoo (catálogo, categorías, proveedores). */
    public static function conexionOtra(): string
    {
        return self::esViejo() ? (self::$original['db'] ?? config('database.principal') ?? 'sqlite') : 'sqlite_viejo';
    }

    /**
     * Nombre que ve el usuario: las pantallas /viejo son el "Odoo viejo" y las principales el "Odoo nuevo";
     * se puede cambiar con ODOO_NOMBRE y ODOO_VIEJO_NOMBRE.
     */
    public static function nombre(bool $viejo): string
    {
        $o = self::base();
        return $viejo ? ($o['viejo']['nombre'] ?? 'Odoo viejo') : ($o['nombre'] ?? 'Odoo nuevo');
    }

    public static function nombreEste(): string
    {
        return self::nombre(self::esViejo());
    }

    public static function nombreOtro(): string
    {
        return self::nombre(!self::esViejo());
    }

    /** route() que se queda en la misma instancia: en el Odoo viejo usa las rutas "viejo.*". */
    public static function ruta(string $nombre, mixed $parametros = []): string
    {
        return route(self::nombreRuta($nombre), $parametros);
    }

    public static function nombreRuta(string $nombre): string
    {
        return self::pantallaViejo() ? 'viejo.' . $nombre : $nombre;
    }
}
