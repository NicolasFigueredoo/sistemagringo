<?php

namespace App\Services;

/**
 * Lee de un nombre qué producto es: familia, tipo, marca, diámetro, largo y variantes.
 *
 *   "C/U EZETA MAX MECHA A/RAP 1.00 MM"  -> MECHA · ACERO RAPIDO · EZETA · Ø 1 · [MAX]
 *   "mecha 1.00 mm acero rapido N"       -> MECHA · ACERO RAPIDO · Ø 1
 *   "mecha widia 10*25"                  -> MECHA · WIDIA · Ø 10 · largo 250
 *   "MECHA SDS PLUS 10 X 160 MM"         -> MECHA · SDS PLUS · Ø 10 · largo 160
 *
 * Sirve para cruzar listas donde el proveedor y Odoo escriben lo mismo con otras palabras
 * (comparten tipo y medida, no el texto). Si no encuentra familia, tipo o diámetro devuelve null:
 * no se adivina, el renglón sigue por el camino de siempre.
 *
 * Por ahora entiende mechas; otra familia se agrega sumando sus tipos en FAMILIAS.
 * Sin dependencias de Laravel.
 */
class Atributos
{
    /** Palabras distintas que quieren decir lo mismo. Se aplican en orden, sobre el texto en mayúsculas. */
    private const SINONIMOS = [
        '~\bC\s*/\s*U\b~'                          => ' ',
        '~\bS\s*/\s*DATOS\b~'                      => ' ',
        '~\bBROCAS?\b|\bMECHAS\b~'                 => ' MECHA ',
        '~\bA\s*/\s*RAP(IDO)?\b\.?~'               => ' ACERO RAPIDO ',
        '~\bAC(ERO|\.)?\s*RAP(IDO)?\b\.?~'         => ' ACERO RAPIDO ',
        '~\bHSS\b~'                                => ' ACERO RAPIDO ',
        '~\bWIDIA\s+COMUN\b~'                      => ' WIDIA ',
        '~\bWIDIAS\b|\bVIDIA\b|\bWIDEA\b~'         => ' WIDIA ',
        '~\bCONO\b|\bCONIC[OA]S?\b~'               => ' CONICA ',
        '~\bSDS\s*-?\s*(\+|PLUS\b)~'               => ' SDS PLUS ',
        '~\bSDS\s*-?\s*MAX\b~'                     => ' SDS MAX ',
        '~\bD(OBLE)?\s*/\s*P(UNTA|TA)?\b|\bDOBLE\s+PTA\b\.?~' => ' DOBLE PUNTA ',
        '~\bTIT(AN)?\b\.?|\bTITANIUM\b~'           => ' TITANIO ',
        '~\bPORCEL\b\.?|\bPORCELANATOS\b~'         => ' PORCELANATO ',
        '~\bP\s*/\s*~'                             => ' PARA ',
        '~\bMAD\b\.?~'                             => ' MADERA ',
    ];

    /** familia => [tipo => patrón]. El orden importa: gana el primero que aparece ("doble punta" antes que "acero rápido"). */
    private const FAMILIAS = [
        'MECHA' => [
            'SDS MAX'      => '\bSDS MAX\b',
            'SDS PLUS'     => '\bSDS( PLUS)?\b',
            'PORCELANATO'  => '\bPORCELANATO\b',
            'VIDRIO'       => '\bVIDRIO\b',
            'WIDIA'        => '\bWIDIA\b|\bHORMIGON\b|\bMAMPOSTERIA\b',
            'DOBLE PUNTA'  => '\bDOBLE PUNTA\b',
            'CONICA'       => '\bCONICA\b',
            'ESCALONADA'   => '\bESCALONADA\b',
            'PALA'         => '\bPALA\b|\bPLANA PARA MADERA\b',
            'MADERA'       => '\bPARA MADERA\b|\b(3|TRES) PUNTAS\b',
            'RADIAL'       => '\bRADIAL\b',
            'TITANIO'      => '\bTITANIO\b',
            'COBALTO'      => '\bCOBALTO\b',
            'ACERO RAPIDO' => '\bACERO RAPIDO\b',
        ],
    ];

    /** Tipos que se venden en varios largos: sin el largo no se sabe cuál es. */
    public const LARGO_OBLIGATORIO = ['SDS PLUS', 'SDS MAX', 'WIDIA'];

    public const MARCAS = ['EZETA', 'NEIKE', 'BOSCH', 'FISCHER', 'DEWALT', 'MAKITA', 'BAHCO', 'STANLEY', 'TRUPER', 'IRWIN',
        'SKIL', 'DREMEL', 'KREATOR', 'LUSQTOFF', 'GAMMA', 'INGCO', 'BLACK DECKER', 'HAMILTON', 'MILWAUKEE', 'CROSSMASTER', 'BREMEN'];

    /** Palabras que cambian el producto aunque tipo y medida coincidan. */
    private const VARIANTES = ['MAX' => '(?<!SDS )\bMAX\b', 'INOX' => '\bINOX\b', 'CORTA' => '\bCORTA\b', 'LARGA' => '\b(EXTRA |SERIE )?LARGA\b'];

    /**
     * Texto comparable: mayúsculas, sin tildes ni Ø, coma decimal a punto, "2.50" -> "2.5", unidad pegada ("2 mm" -> "2MM"),
     * sinónimos y sin las marcas de estado que Odoo tiene al final ("N", "N.", "*", "**", "+ .").
     */
    public static function normalizar(string $s): string
    {
        $s = mb_strtoupper($s, 'UTF-8');
        $s = strtr($s, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N', 'Ø' => ' ', '⌀' => ' ', '×' => 'X']);
        $s = preg_replace('/(\d),(\d)/', '$1.$2', $s);
        // "2.50" -> "2.5", "2.0" -> "2" (con tres decimales puede ser un número de miles: "1.000" no se toca)
        $s = preg_replace_callback('/(?<![\d.])(\d+\.\d{1,2})(?![\d.])/', fn ($m) => self::num((float) $m[1]), $s);
        $s = preg_replace('/(\d)\s*(MM|CM|MTS|MT)\b\.?/', '$1$2', $s);
        $s = preg_replace('/(\s+(N\.?|\*+|\+\s*\.?|\.))+\s*$/', '', ' ' . $s);
        foreach (self::SINONIMOS as $patron => $por) $s = preg_replace($patron, $por, $s);
        return trim(preg_replace('/\s+/', ' ', $s));
    }

    /**
     * @return array{familia:string,tipo:string,marca:?string,diametro:float,pulgadas:bool,largo:?float,variantes:string[]}|null
     */
    public static function extraer(?string $nombre, ?string $categoria = null): ?array
    {
        $s = ' ' . self::normalizar((string) $nombre) . ' ';
        // juegos y sets son otro producto: no tienen una medida
        if (preg_match('/\b(JUEGO|SET|KIT|ESTUCHE|BLISTER DE|\d+\s*(PZ|PZS|PZAS|PIEZAS))\b/', $s)) return null;

        $familia = null;
        foreach (array_keys(self::FAMILIAS) as $f) {
            if (preg_match('/\b' . $f . '\b/', $s)) { $familia = $f; break; }
        }
        // "widia 10*25", "SDS PLUS 6 X 110": el nombre arranca con el tipo y no dice "mecha"
        if (!$familia && preg_match('/^\s*(WIDIA|SDS)\b/', $s)) $familia = 'MECHA';
        if (!$familia) return null;

        $tipo = null;
        foreach (self::FAMILIAS[$familia] as $t => $patron) {
            if (preg_match('/' . $patron . '/', $s)) {
                $tipo = $t;
                $s = preg_replace('/' . $patron . '/', ' ', $s);   // "3 PUNTAS" no es una medida
                break;
            }
        }
        if (!$tipo) return null;

        $marca = self::marca($s) ?? self::marca((string) $categoria);
        if ($marca) $s = str_replace($marca, ' ', $s);

        [$diametro, $pulgadas, $largo] = self::medidas($s, $sinMedidas);
        if (!$diametro) return null;

        $variantes = [];
        foreach (self::VARIANTES as $v => $patron) {
            if (preg_match('/' . $patron . '/', $sinMedidas)) $variantes[] = $v;
        }
        // con el largo en número, "LARGA" no agrega nada ("LARGA 250" = "10*25")
        if ($largo) $variantes = array_values(array_diff($variantes, ['LARGA', 'CORTA']));

        return compact('familia', 'tipo', 'marca', 'diametro', 'pulgadas', 'largo', 'variantes');
    }

    public static function marca(string $texto): ?string
    {
        $texto = ' ' . mb_strtoupper($texto, 'UTF-8') . ' ';
        foreach (self::MARCAS as $m) {
            if (preg_match('/\b' . $m . '\b/', $texto)) return $m;
        }
        return null;
    }

    /**
     * @return array{0:?float,1:bool,2:?float} [diámetro en mm, vino en pulgadas, largo en mm]
     * @param-out string $resto el texto sin las medidas (para buscar variantes)
     */
    private static function medidas(string $s, ?string &$resto = null): array
    {
        $diametro = $largo = null;
        $pulgadas = false;
        $mm = fn (string $n, string $unidad, bool $esLargo) => match (true) {
            str_starts_with($unidad, 'CM') => (float) $n * 10,
            str_starts_with($unidad, 'MT') => (float) $n * 1000,
            // "widia 10*25": el largo sin unidad y corto está en centímetros
            $esLargo && $unidad === '' && (float) $n < 50 => (float) $n * 10,
            default => (float) $n,
        };

        // diámetro x largo: "10 X 160MM", "10*25", "14 X 40CM"
        // ("6 X 10 U" es una cantidad, no un largo)
        if (preg_match('/(?<![\d.\/])(\d+(?:\.\d+)?)(MM)?\s*[X*]\s*(\d+(?:\.\d+)?)(MM|CM|MTS|MT)?\b(?!\s*(U|UN|UNID|UNIDADES|PZ|PZS)\b)/', $s, $m)) {
            $diametro = (float) $m[1];
            $largo = $mm($m[3], $m[4] ?? '', true);
            $s = str_replace($m[0], ' ', $s);
        }
        // "LARGA 250", "LARGO 25CM", "L 160"
        if (!$largo && preg_match('/\b(?:LARG[OA]|L)\s*:?\s*(\d+(?:\.\d+)?)(MM|CM|MTS|MT)?\b/', $s, $m)) {
            $largo = $mm($m[1], $m[2] ?? '', true);
            $s = str_replace($m[0], ' LARGA ', $s);
        }
        if (!$diametro && preg_match('/(?<![\d.\/])(\d+(?:\.\d+)?)MM\b/', $s, $m)) {
            $diametro = (float) $m[1];
            $s = str_replace($m[0], ' ', $s);
        }
        // pulgadas: "1/4", "1 1/2", "3/8\""
        if (!$diametro && preg_match('/(?<![\d.\/])(?:(\d+)[\s-]+)?(\d+)\/(\d+)("|\'\'|PULG\b)?/', $s, $m) && (int) $m[3] > 0) {
            $diametro = round(((int) $m[1] + (int) $m[2] / (int) $m[3]) * 25.4, 2);
            $pulgadas = true;
            $s = str_replace($m[0], ' ', $s);
        }
        // un número suelto ("mecha widia 6"), que no sea cantidad ni otra unidad
        if (!$diametro && preg_match('/(?<![\d.\/A-Z])(\d+(?:\.\d+)?)(?![\d.\/]|CM|MT|%|\s*(U|UN|UNID|UNIDADES|GR|KG|V|W)\b)/', $s, $m)) {
            $diametro = (float) $m[1];
            $s = str_replace($m[0], ' ', $s);
        }
        $resto = $s;
        return [$diametro ?: null, $pulgadas, $largo ?: null];
    }

    /**
     * Qué tan probable es que dos fichas sean el mismo producto, de 0 a 100. null = seguro que no (otra medida, otro largo, otra marca).
     * $costoA / $costoB: costo de la lista y costo en Odoo (0 o null = no se sabe).
     *
     *   base 70 (mismo tipo y diámetro)
     *   precio: Odoo / lista entre 0,8 y 1,25 -> +25 · entre 0,6 y 1,6 -> +15 · entre 0,3 y 3 -> 0 · fuera -> -30
     *   misma marca +5 · variante distinta (MAX / común) -10 · falta el largo en SDS o widia -10
     *
     * @return array{puntaje:int,motivo:string,dif:?int}|null  dif = % del costo de Odoo contra la lista
     */
    public static function comparar(array $a, array $b, ?float $costoA = null, ?float $costoB = null): ?array
    {
        if ($a['familia'] !== $b['familia'] || $a['tipo'] !== $b['tipo']) return null;
        $tolerancia = $a['pulgadas'] || $b['pulgadas'] ? 0.1 : 0.001;
        if (abs($a['diametro'] - $b['diametro']) > $tolerancia) return null;
        if ($a['marca'] && $b['marca'] && $a['marca'] !== $b['marca']) return null;
        if ($a['largo'] && $b['largo'] && abs($a['largo'] - $b['largo']) > 1) return null;

        $puntaje = 70;
        $motivo = ['tipo', 'medida'];
        if ($a['largo'] && $b['largo']) $motivo[] = 'largo';
        elseif (in_array($a['tipo'], self::LARGO_OBLIGATORIO, true) && ($a['largo'] || $b['largo'])) $puntaje -= 10;
        if ($a['marca'] && $a['marca'] === $b['marca']) { $puntaje += 5; $motivo[] = 'marca'; }
        if (array_diff($a['variantes'], $b['variantes']) || array_diff($b['variantes'], $a['variantes'])) $puntaje -= 10;

        $dif = null;
        if ($costoA > 0 && $costoB > 0) {
            $r = $costoB / $costoA;
            $dif = (int) round(($r - 1) * 100);
            if ($r >= 0.8 && $r <= 1.25)     { $puntaje += 25; $motivo[] = 'precio'; }
            elseif ($r >= 0.6 && $r <= 1.6)  { $puntaje += 15; $motivo[] = 'precio'; }
            elseif ($r < 0.3 || $r > 3)      { $puntaje -= 30; $motivo[] = 'precio muy distinto'; }
        }
        return ['puntaje' => max(0, min(100, $puntaje)), 'motivo' => implode(' + ', $motivo), 'dif' => $dif];
    }

    /** Las dos fichas son de la misma familia pero seguro otro producto (otro tipo o medida). */
    public static function distintos(?array $a, ?array $b): bool
    {
        return $a && $b && $a['familia'] === $b['familia'] && self::comparar($a, $b) === null;
    }

    private static function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }
}
