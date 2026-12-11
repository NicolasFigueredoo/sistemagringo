<?php
require __DIR__ . '/../app/Services/Precios.php';
require __DIR__ . '/../app/Services/Atributos.php';
require __DIR__ . '/../app/Services/Matcher.php';
require __DIR__ . '/../app/Services/LectorLista.php';
require __DIR__ . '/../app/Services/LectorListaIA.php';

use App\Services\{Precios, Atributos, Matcher, LectorLista, LectorListaIA};

$fallas = 0;
function ok($cond, $msg) { global $fallas; echo ($cond ? "  ✓ " : "  ✗ ") . $msg . "\n"; if (!$cond) $fallas++; }

echo "Números:\n";
foreach (['4.109,37' => 4109.37, '12.500' => 12500, '1,234.56' => 1234.56, '1234.56' => 1234.56, '$ 2.180,50' => 2180.5, '1350' => 1350, '0,5' => 0.5, 'abc' => null] as $in => $esp) {
    ok(Precios::numero($in) === ($esp === null ? null : (float) $esp), "'$in' -> " . var_export(Precios::numero($in), true));
}

echo "Precios:\n";
$c = Precios::costo(4109.37, 5);                ok($c == 3903.90, "costo con 5% dto = $c");
$c2 = Precios::costo(1210, 0, true);            ok($c2 == 1000.0, "lista con IVA 1210 -> costo $c2");
$v = Precios::venta(1000, 60, true);            ok($v == 1936.0, "1000 +60% +IVA = $v");
$v2 = Precios::venta(1000, 60, false);          ok($v2 == 1600.0, "1000 +60% sin IVA = $v2");
$v3 = Precios::venta(1000, 61, true, 50);       ok($v3 == 1950.0, "redondeo a 50: $v3");
$mg = Precios::margenDesdePrecio(1000, 2000, true); ok(abs($mg - 65.29) < 0.01, "precio a mano 2000 -> margen $mg%");

echo "Matching:\n";
$catalogo = [
    ['id' => 1, 'nombre' => 'PALO DE ESCOBA MADERA 1.20 MTS', 'barcode' => '7790001000024', 'default_code' => 'P-120'],
    ['id' => 2, 'nombre' => 'Escoba Plástica Reforzada',      'barcode' => null,            'default_code' => null],
    ['id' => 3, 'nombre' => 'PERCHAS AUTOADHESIVAS 18MM X 5U', 'barcode' => null,            'default_code' => null],
    ['id' => 4, 'nombre' => 'PERCHAS AUTOADHESIVAS 35MM X 2U', 'barcode' => null,            'default_code' => null],
    ['id' => 5, 'nombre' => 'TORNILLO AUTOPERFORANTE 6X35',    'barcode' => '7790001000048', 'default_code' => null],
    ['id' => 6, 'nombre' => 'ESCOBILLON INTERIOR',              'barcode' => null,            'default_code' => null],
];
$mt = new Matcher($catalogo, ['c:CIN-48' => 6]);

$r = $mt->buscar('7790001000024', 'PAL-12', 'PALO DE ESCOBA');
ok($r['match'] === 'barcode' && $r['odoo_product_id'] === 1, "barcode exacto -> verde (#1)");

$r = $mt->buscar(null, null, 'ESCOBA PLASTICA REFORZADA');
ok($r['match'] === 'nombre' && $r['odoo_product_id'] === 2, "nombre idéntico sin acento -> amarillo (#2)");

$r = $mt->buscar(null, null, 'ESCOBA');
ok($r['odoo_product_id'] === null, "'ESCOBA' NUNCA se asigna solo (match={$r['match']})");
echo "     candidatos: " . implode(' | ', array_map(fn($c) => "{$c['nombre']} ({$c['score']})", $r['candidatos'])) . "\n";

$r = $mt->buscar(null, null, 'PERCHAS AUTOADHESIVAS 18MM X 5 U');
ok($r['match'] === 'nombre' && $r['odoo_product_id'] === 3, "'18MM X 5 U' = '18MM X 5U' -> amarillo, el de 18mm");

$r = $mt->buscar(null, null, 'PERCHAS AUTOADHESIVAS 25MM X 5 U');
ok($r['odoo_product_id'] === null && !array_filter($r['candidatos'], fn($c) => in_array($c['id'], [3, 4])), "perchas 25mm -> NO sugiere las de 18mm ni 35mm");

$r = $mt->buscar(null, null, 'TORNILLO AUTOPERFORANTE 6 X 35');
ok(($r['candidatos'][0]['id'] ?? $r['odoo_product_id']) === 5, "tornillo 6x35 -> sugiere el 6X35");

$r = $mt->buscar(null, 'CIN-48', 'CINTA EMBALAR');
ok($r['match'] === 'mapeo' && $r['odoo_product_id'] === 6, "asociación guardada -> verde");
$r = (new Matcher($catalogo, ['c:XX-1' => Matcher::IGNORAR]))->buscar('7790001000024', 'XX-1', 'PALO DE ESCOBA');
ok($r['match'] === 'barcode', "el código de barras gana a un 'no hacer nada' viejo");
$r = (new Matcher($catalogo, ['c:XX-1' => Matcher::IGNORAR]))->buscar(null, 'XX-1', 'Escoba Plástica Reforzada');
ok($r['match'] === 'ignorado' && $r['odoo_product_id'] === null, "'no hacer nada' guardado -> ignorado");

$r = $mt->buscar(null, null, 'MARTILLO GALPONERO');
ok($r['match'] === 'ninguno', "sin nada parecido -> gris");

$r = $mt->buscar('7790001000024.0', null, null);
ok($r['match'] === 'barcode', "EAN con '.0' de Excel también matchea");

echo "Por código:\n";
$catCod = [
    ['id' => 10, 'nombre' => 'disco 9 diamantado aliafor',     'barcode' => null,    'default_code' => 'LS-9'],
    ['id' => 11, 'nombre' => 'PINZA 6 BULIT',                  'barcode' => null,    'default_code' => 'PZA P10 PS6'],
    ['id' => 12, 'nombre' => 'alambre galv 16',                'barcode' => null,    'default_code' => '022014'],
    ['id' => 13, 'nombre' => 'pasador doble 100',              'barcode' => '12445', 'default_code' => null],
    ['id' => 14, 'nombre' => 'TUERCA 100',                     'barcode' => null,    'default_code' => '100'],
    ['id' => 15, 'nombre' => 'MECHA WIDIA 8MM',                'barcode' => null,    'default_code' => 'MW-8'],
];
$mc = new Matcher($catCod, [], [['codigo' => 'ABC.990', 'product_id' => 15]]);
$r = $mc->buscar(null, 'ls 9', 'Láser General 9"');
ok($r['match'] === 'codigo' && $r['odoo_product_id'] === 10, "referencia interna sin guión ('ls 9' = 'LS-9') -> verde");
$r = $mc->buscar(null, 'PZA-P10-PS6', 'PINZA');
ok($r['odoo_product_id'] === 11, "referencia con espacios en Odoo y guiones en la lista");
$r = $mc->buscar(null, '22014', 'ALAMBRE');
ok($r['match'] === 'codigo' && $r['odoo_product_id'] === 12, "ceros adelante no importan (22014 = 022014)");
$r = $mc->buscar(null, '12445', 'PASADOR');
ok($r['odoo_product_id'] === 13, "código cargado en el código de barras corto de Odoo");
$r = $mc->buscar(null, '100', 'TUERCA');
ok($r['match'] === 'nombre' && $r['odoo_product_id'] === 14, "código corto ('100') -> hay que confirmarlo");
$r = $mc->buscar(null, 'abc-990', 'MECHA');
ok($r['match'] === 'codigo' && $r['odoo_product_id'] === 15, "código del proveedor cargado en Odoo -> verde");
$r = $mc->buscar(null, 'XX-1', 'MW-8 MECHA WIDIA', ['MW-8']);
ok($r['match'] === 'nombre' && $r['odoo_product_id'] === 15, "segundo código pegado a la descripción -> amarillo");
$r = (new Matcher($catCod, [], [['codigo' => 'ABC.990', 'product_id' => 15]], false))->buscar(null, 'ABC990', 'MECHA');
ok($r['match'] === 'nombre', "código de proveedor sin saber cuál es el proveedor en Odoo -> confirmar");

$mb = new Matcher([['id' => 30, 'nombre' => 'bomba vasser 1/2 hp PERIFERICA N', 'barcode' => '1253', 'default_code' => null]]);
$r = $mb->buscar(null, '1253', 'LLAVE TERMICA BIPOLAR 25A');
ok($r['odoo_product_id'] === null, "código de barras corto de Odoo ('1253') con otro nombre -> no se asocia");
$r = $mb->buscar(null, '1253', 'BOMBA PERIFERICA VASSER 1/2 HP');
ok($r['match'] === 'codigo' && $r['odoo_product_id'] === 30, "código de barras corto con nombre parecido -> verde");

$mp = new Matcher([['id' => 20, 'nombre' => 'POXIPOL gris 108G/70ML 10 MIN', 'barcode' => null, 'default_code' => 'ST00118']]);
$r = $mp->buscar(null, 'ST00118-POXIPOL', 'Met. 10 MIN. 108G / 70ML');
ok($r['match'] === 'codigo' && $r['odoo_product_id'] === 20, "código con la marca pegada ('ST00118-POXIPOL' = 'ST00118') -> verde");

// referencia con un código por proveedor: "1049 / 034099", con o sin espacios, o sin la barra
$mv = new Matcher([
    ['id' => 40, 'nombre' => 'CANILLA ESFERICA 1/2', 'barcode' => null, 'default_code' => '1049 / 034099'],
    ['id' => 41, 'nombre' => 'CODO PVC 40',          'barcode' => null, 'default_code' => '2077/ 551200'],
    ['id' => 42, 'nombre' => 'TEE PVC 50',           'barcode' => null, 'default_code' => '3088/661300'],
    ['id' => 43, 'nombre' => 'CUPLA PVC 63',         'barcode' => null, 'default_code' => '4099 771400'],
    ['id' => 44, 'nombre' => 'NIPLE 3/4',            'barcode' => null, 'default_code' => 'NP-3/4'],
    ['id' => 45, 'nombre' => 'LLAVE DE PASO 1"',     'barcode' => null, 'default_code' => 'LP-1', 'ncm' => '5512 / 088123'],
]);
foreach ([['1049', 40], ['034099', 40], ['34099', 40], ['2077', 41], ['551200', 41], ['3088', 42], ['661300', 42], ['4099', 43], ['771400', 43]] as [$cod, $id]) {
    $r = $mv->buscar(null, $cod, 'X');
    ok($r['match'] === 'codigo' && $r['odoo_product_id'] === $id, "referencia con dos códigos: '$cod' encuentra el producto $id");
}
ok(Matcher::codigosVarios('NP-3/4') === ['NP34'], "una medida ('NP-3/4') no se separa en códigos");
$r = $mv->buscar(null, '088123', 'X');
ok($r['match'] === 'codigo' && $r['odoo_product_id'] === 45, "NCM como segundo código (también con dos códigos)");
$r = $mv->buscar(null, 'LP-1', 'X');
ok($r['match'] === 'codigo' && $r['odoo_product_id'] === 45, "la referencia sigue teniendo prioridad");

// la misma referencia en dos productos: no se elige solo, pero se ofrecen los dos (primero el de nombre parecido)
$md = new Matcher([
    ['id' => 50, 'nombre' => 'MANGUERA RIEGO 1/2 x 25M', 'barcode' => null, 'default_code' => '1616'],
    ['id' => 51, 'nombre' => 'ROCIADOR PLASTICO',        'barcode' => null, 'default_code' => '1616 / 0450'],
    ['id' => 52, 'nombre' => 'BALDE 10L',                'barcode' => null, 'default_code' => '9999'],
]);
$r = $md->buscar(null, '1616', 'ROCIADOR PLAST');
ok($r['match'] === 'parecido' && array_slice(array_column($r['candidatos'], 'id'), 0, 2) === [51, 50], "referencia repetida en dos productos -> se ofrecen los dos para elegir");

echo "Atributos (mechas):\n";
$a = Atributos::extraer('C/U EZETA MAX MECHA A/RAP 1.00 MM');
ok($a && $a['tipo'] === 'ACERO RAPIDO' && $a['marca'] === 'EZETA' && $a['diametro'] == 1.0 && $a['variantes'] === ['MAX'], "Sibon A/RAP 1.00 MM: " . json_encode($a));
$a = Atributos::extraer('mecha 1.00 mm acero rapido N');
ok($a && $a['tipo'] === 'ACERO RAPIDO' && $a['diametro'] == 1.0 && !$a['marca'] && !$a['variantes'], "Odoo 'acero rapido N': " . json_encode($a));
ok(Atributos::extraer('mecha 6,50 mm acero rapido *')['diametro'] == 6.5, "6,50 mm = 6.5");
ok(Atributos::extraer('MECHA A/RAP Ø 6.5')['diametro'] == 6.5, "Ø 6.5 = 6.5");
$a = Atributos::extraer('mecha widia 10*25');
ok($a && $a['tipo'] === 'WIDIA' && $a['diametro'] == 10.0 && $a['largo'] == 250.0, "widia 10*25 = Ø10 largo 250: " . json_encode($a));
$b = Atributos::extraer('C/U NEIKE MECHA WIDIA COMUN 10 MM LARGA 250');
ok($b && $b['largo'] == 250.0 && !$b['variantes'], "WIDIA COMUN 10 MM LARGA 250: " . json_encode($b));
ok(Atributos::comparar($a, $b) !== null, "widia 10*25 = NEIKE 10 LARGA 250");
$s1 = Atributos::extraer('MECHA SDS PLUS 10 X 160 MM');
$s2 = Atributos::extraer('mecha sds+ 10x350');
ok($s1 && $s1['tipo'] === 'SDS PLUS' && $s1['largo'] == 160.0 && $s2['largo'] == 350.0 && Atributos::comparar($s1, $s2) === null, "SDS 10x160 ≠ 10x350");
ok(Atributos::extraer('mecha sds 14 x 40 cm')['largo'] == 400.0, "14 x 40 cm = largo 400");
ok(Atributos::extraer('MECHA A/RAP 1/2')['diametro'] == 12.7, "1/2 pulgada = 12.7 mm");
ok(Atributos::extraer('JUEGO MECHAS A/RAP 13 PIEZAS') === null, "un juego no es una mecha");
ok(Atributos::extraer('MECHA MADERA 3 PUNTAS 8 MM')['diametro'] == 8.0, "'3 PUNTAS' no es la medida");
ok(Atributos::extraer('DESTORNILLADOR PHILLIPS 6 MM') === null, "otra familia: no se interpreta");
ok(Atributos::extraer('MECHA EZETA 6 MM') === null, "sin tipo: no se interpreta");
ok(Atributos::comparar(Atributos::extraer('EZETA MECHA WIDIA 6 MM'), Atributos::extraer('NEIKE MECHA WIDIA 6 MM')) === null, "EZETA ≠ NEIKE");

$cat = [
    ['id' => 50, 'nombre' => 'mecha 1.00 mm acero rapido N', 'barcode' => null, 'default_code' => '12143', 'costo' => 3874],
    ['id' => 51, 'nombre' => 'mecha 1.50 mm acero rapido',   'barcode' => null, 'default_code' => null,    'costo' => 4100],
    ['id' => 52, 'nombre' => 'mecha widia 6 mm',             'barcode' => null, 'default_code' => null,    'costo' => 2000],
    ['id' => 53, 'nombre' => 'mecha conica 5 mm',            'barcode' => null, 'default_code' => null,    'costo' => 2666],
    ['id' => 54, 'nombre' => 'mecha 6.50 mm acero rapido',   'barcode' => null, 'default_code' => null,    'costo' => 9000],
    ['id' => 55, 'nombre' => 'mecha 6,5 mm acero rapido +',  'barcode' => null, 'default_code' => null,    'costo' => 9300],
];
$mm = new Matcher($cat);
$r = $mm->buscar(null, '1549-01', 'C/U EZETA MAX MECHA A/RAP 1.00 MM', [], 3873);
ok($r['match'] === 'nombre' && $r['odoo_product_id'] === 50 && str_contains($r['motivo'], 'precio'), "EZETA MAX 1.00 -> 'mecha 1.00 mm acero rapido' por tipo+medida+precio ({$r['puntaje']} pts)");
$r = $mm->buscar(null, '1550-01', 'C/U EZETA MECHA A/RAP 1.00 MM', [], 1900);
ok($r['odoo_product_id'] === 50 && $r['puntaje'] < 80, "la línea común también cae ahí pero con menos puntaje ({$r['puntaje']})");
$r = $mm->buscar(null, null, 'C/U EZETA MECHA A/RAP 2.00 MM', [], 4000);
ok($r['odoo_product_id'] === null && !array_filter($r['candidatos'], fn ($c) => in_array($c['id'], [50, 51])), "2 mm no existe -> no propone la de 1 ni la de 1.5");
$r = $mm->buscar(null, null, 'C/U EZETA MECHA CONICA 5 MM', [], 205653);
ok($r['match'] === 'parecido' && $r['candidatos'][0]['id'] === 53 && str_contains($r['candidatos'][0]['motivo'], 'muy distinto'), "cónica 5 mm con precio 77 veces más: solo para elegir");
$r = $mm->buscar(null, null, 'C/U EZETA MECHA A/RAP 6.50 MM', [], 9100);
ok($r['match'] === 'parecido' && count($r['candidatos']) === 2, "dos productos de 6.5 mm en Odoo -> elegir cuál");
ok(in_array('1', Matcher::tokens(Matcher::normalizar('mecha 1.00 mm'))), "texto: '1.00' = '1'");

echo "Descuentos encadenados:\n";
ok(Precios::descuento('50+13') == 56.5, "50+13 = 56,5%");
ok(Precios::descuento('50 % + 13 %') == 56.5, "50 % + 13 % = 56,5%");
ok(Precios::descuento('10') == 10.0, "10 = 10%");
ok(Precios::descuento('') === null, "vacío = sin descuento");
ok(Precios::textoDescuento('50 + 13') === '50+13' && Precios::textoDescuento('10') === null, "texto solo si es encadenado");
ok(Precios::costo(1000, Precios::descuento('50+13')) == 435.0, "1000 con 50+13 = 435");

echo "Lista leída con IA:\n";
$r = LectorListaIA::aFilas([
    ['columnas_precio' => ['VENTA + iva', 'PVP+iva'], 'indice_costo' => 0, 'precios_con_iva' => true, 'items' => [
        ['codigo_barras' => null, 'codigo' => '8670', 'descripcion' => 'Taladro 20V', 'precios' => [193750, 261563]],
        ['codigo_barras' => '7791772037563', 'codigo' => null, 'descripcion' => 'TERMICA 10A', 'precios' => [107903.25, 0]],
    ]],
    ['columnas_precio' => [], 'indice_costo' => 0, 'precios_con_iva' => false, 'items' => [
        ['codigo_barras' => null, 'codigo' => '8670', 'descripcion' => 'Taladro 20V', 'precios' => [193750, 261563]],   // repetido entre tramos
        ['codigo_barras' => null, 'codigo' => 'X', 'descripcion' => 'Sin precio', 'precios' => []],
    ]],
]);
ok(count($r['filas']) === 3 && $r['filas'][0][3] === 'VENTA + iva', "encabezado + 2 productos (sin repetidos ni sin precio)");
ok($r['columnas']['col_precio'] === 3 && $r['columnas']['fila_inicio'] === 2 && $r['precios_con_iva'], "columna de costo e IVA");
ok($r['filas'][2][0] === '7791772037563' && Precios::numero($r['filas'][2][3]) == 107903.25, "EAN y precio cortado en dos líneas");
ok(Precios::numero($r['filas'][1][3]) == 193750.0, "precio sin decimales");
$t = LectorListaIA::tramos(str_repeat("producto   1.234,56\n", 3000) . "\f" . str_repeat("otro      5,00\n", 3000));
ok(count($t) === 2, "texto largo partido en tramos por página");

echo "Reajuste sin IVA:\n";
$v4 = Precios::venta(1000, 50, false);          ok($v4 == 1500.0, "costo 1000 + 50% = $v4");

echo "PDF:\n";
$filas = LectorLista::leer(__DIR__ . '/lista_prueba.pdf');
foreach ($filas as $f) echo "     " . json_encode($f, JSON_UNESCAPED_UNICODE) . "\n";
$cols = LectorLista::detectarColumnas($filas);
echo "     columnas: " . json_encode($cols) . "\n";
ok($cols['col_barcode'] === 0 && $cols['col_precio'] === 4 && $cols['col_nombre'] === 2 && $cols['col_codigo'] === 1, "columnas detectadas bien");
$perchas = array_values(array_filter($filas, fn($f) => str_contains(implode(' ', $f), 'PERCHAS')))[0];
ok($perchas[0] === '' && $perchas[1] === 'AFX-P18' && $perchas[4] === '4.109,37', "renglón sin código de barras NO corre las columnas");
$escoba = $filas[0];
ok($escoba[0] === '7790001000017' && $escoba[1] === 'ESC-01', "EAN + código del proveedor separados");

echo "CSV:\n";
$csv = sys_get_temp_dir() . '/l.csv';
file_put_contents($csv, "Codigo;Descripcion;Precio\nA1;Escoba plastica reforzada;1.500,00\n");
$f = LectorLista::leer($csv);
$cc = LectorLista::detectarColumnas($f);
ok($cc['col_precio'] === 2 && $cc['col_nombre'] === 1 && $cc['fila_inicio'] === 2, "CSV con ; detectado: " . json_encode($cc));

echo $fallas ? "\n$fallas FALLAS\n" : "\nTODO OK\n";
