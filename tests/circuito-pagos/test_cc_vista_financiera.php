<?php
// Cuenta corriente: vista financiera por medio de pago (R-00000727, 2026-12-11).
// En la financiera cada pago se nombra por su medio, va en la fecha en que la plata salió del
// banco (o en su fecha pactada si es un eCheq sin acreditar) y conserva OPA y facturas.
use App\Exports\CuentaCorrienteExport;
use App\Http\Controllers\Tesoreria\Repository\TesCuentaCorrienteRepository as CC;
use Illuminate\Support\Facades\DB;

$ok = fn($c) => $c ? ">>> OK\n" : ">>> FALLA\n";
$r = [];
$cc = app(CC::class);
$benefs = DB::table('tb_tes_orden_pago')->whereNotNull('id_prestador')->distinct()->limit(60)->pluck('id_prestador');
$pagos = fn($l) => array_values(array_filter($l, fn($m) => in_array($m['tipo'], ['PAGO', 'INSTRUMENTO'], true)));
$clave = fn($m) => $m['tipo'] . '|' . $m['num_orden_pago'] . '|' . $m['haber'];

echo "--- 1: las dos vistas tienen los mismos renglones y cierran con el mismo saldo ---\n";
$malos = 0; $total = 0;
foreach ($benefs as $b) {
    $eco = $cc->movimientosDosSaldos($b, 'PRESTADOR');
    $fin = $cc->movimientosDosSaldos($b, 'PRESTADOR', null, null, CC::CRITERIO_RECEPCION, CC::VISTA_FINANCIERA);
    if (!$eco) { continue; }
    $total++;
    $ke = array_map($clave, $eco); sort($ke);
    $kf = array_map($clave, $fin); sort($kf);
    if ($ke !== $kf
        || abs(end($eco)['saldo_financiero'] - end($fin)['saldo_financiero']) > 0.01
        || abs(end($eco)['saldo_economico'] - end($fin)['saldo_economico']) > 0.01) { $malos++; }
}
echo "  beneficiarios {$total}, distintos {$malos}\n";
$r[] = ($total > 0 && $malos === 0);
echo $ok(end($r));

echo "--- 2: financiera: medio sin OPA adelante, OPA y facturas conservados, ordenada ---\n";
$conOpa = 0; $sinNum = 0; $sinFact = 0; $desorden = 0; $n = 0;
foreach ($benefs as $b) {
    $fin = $cc->movimientosDosSaldos($b, 'PRESTADOR', null, null, CC::CRITERIO_RECEPCION, CC::VISTA_FINANCIERA);
    for ($i = 1; $i < count($fin); $i++) { if ($fin[$i]['fecha'] < $fin[$i - 1]['fecha']) { $desorden++; } }
    foreach ($pagos($fin) as $m) {
        $n++;
        if (str_starts_with($m['detalle'], 'OPA')) { $conOpa++; }
        if (empty($m['num_orden_pago'])) { $sinNum++; }
        if (abs(array_sum(array_column($m['facturas'], 'monto')) - $m['haber']) > 0.01) { $sinFact++; }
    }
}
echo "  pagos {$n}, con OPA en el texto {$conOpa}, sin n° OPA {$sinNum}, desglose != haber {$sinFact}, fuera de orden {$desorden}\n";
$r[] = ($n > 0 && $conOpa + $sinNum + $sinFact + $desorden === 0);
echo $ok(end($r));

echo "--- 3: acreditado va en su fecha de acreditación; sin acreditar, en la pactada y sin bajar ---\n";
$malAcr = 0; $malPend = 0; $acr = 0; $pend = 0;
foreach ($benefs as $b) {
    foreach ($pagos($cc->movimientosDosSaldos($b, 'PRESTADOR', null, null, CC::CRITERIO_RECEPCION, CC::VISTA_FINANCIERA)) as $m) {
        if ($m['baja_financiero']) {
            if ($m['fecha_acreditada'] !== null) { $acr++; if ($m['fecha'] !== $m['fecha_acreditada']) { $malAcr++; } }
        } else {
            $pend++;
            if (($m['fecha_pactada'] && $m['fecha'] !== $m['fecha_pactada']) || $m['estado'] === 'PAGADO') { $malPend++; }
        }
    }
}
echo "  acreditados {$acr} (mal {$malAcr}), pendientes {$pend} (mal {$malPend})\n";
$r[] = ($acr > 0 && $malAcr === 0 && $malPend === 0);
echo $ok(end($r));

echo "--- 4: acreditar un eCheq otro día lo mueve en la financiera y no en la económica ---\n";
$e = DB::table('tb_tes_pago_parcial as pp')
    ->join('tb_tes_pago as p', 'p.id_pago', '=', 'pp.id_pago')
    ->join('tb_tes_orden_pago as o', 'o.id_orden_pago', '=', 'p.id_orden_pago')
    ->whereNotNull('o.id_prestador')->whereNotNull('pp.id_estado_instrumento')
    ->whereNotNull('pp.fecha_ejecucion')->whereNull('pp.fecha_confirma_pago')
    ->select('pp.id_pago_parcial', 'o.id_prestador', 'o.num_orden_pago', 'pp.fecha_ejecucion')
    ->orderByDesc('pp.id_pago_parcial')->first();
if (!$e) {
    echo "  SE SALTEA: no hay eCheq emitido sin acreditar en esta base\n";
} else {
    DB::beginTransaction();
    try {
        $dia = '2026-12-31';
        DB::table('tb_tes_pago_parcial')->where('id_pago_parcial', $e->id_pago_parcial)->update(['fecha_confirma_pago' => $dia]);
        $de = fn($l) => array_values(array_filter($l, fn($m) => $m['num_orden_pago'] === $e->num_orden_pago && $m['fecha_acreditada'] === $dia));
        $fin = $de($cc->movimientosDosSaldos($e->id_prestador, 'PRESTADOR', null, null, CC::CRITERIO_RECEPCION, CC::VISTA_FINANCIERA));
        $eco = $de($cc->movimientosDosSaldos($e->id_prestador, 'PRESTADOR'));
        echo "  OPA {$e->num_orden_pago}: financiera " . ($fin[0]['fecha'] ?? '?') . ", económica " . ($eco[0]['fecha'] ?? '?') . "\n";
        $r[] = (($fin[0]['fecha'] ?? null) === $dia && ($eco[0]['fecha'] ?? null) === substr($e->fecha_ejecucion, 0, 10));
    } finally {
        DB::rollBack();
    }
    echo $ok(end($r));
}

echo "--- 5: con 'Emisión de la OPA' los pagos financieros no se mueven; las facturas sí ---\n";
$malos = 0; $n = 0;
foreach ($benefs->take(25) as $b) {
    $a = $pagos($cc->movimientosDosSaldos($b, 'PRESTADOR', null, null, CC::CRITERIO_RECEPCION, CC::VISTA_FINANCIERA));
    $o = $pagos($cc->movimientosDosSaldos($b, 'PRESTADOR', null, null, CC::CRITERIO_EMISION_OPA, CC::VISTA_FINANCIERA));
    $fa = array_map(fn($m) => $clave($m) . '|' . $m['fecha'], $a); sort($fa);
    $fo = array_map(fn($m) => $clave($m) . '|' . $m['fecha'], $o); sort($fo);
    $n += count($a);
    if ($fa !== $fo) { $malos++; }
}
echo "  pagos {$n}, beneficiarios con fechas distintas {$malos}\n";
$r[] = ($n > 0 && $malos === 0);
echo $ok(end($r));

echo "--- 6: el resumen no cambia con la vista; el Excel financiero sale por medio de pago ---\n";
$b = $benefs->first(fn($b) => count($pagos($cc->movimientosDosSaldos($b, 'PRESTADOR'))) >= 3);
$re = $cc->cuentaCorriente($b, 'PRESTADOR')['resumen'];
$rf = $cc->cuentaCorriente($b, 'PRESTADOR', null, null, null, CC::VISTA_FINANCIERA)['resumen'];
unset($re['vista'], $rf['vista']);
$filas = (new CuentaCorrienteExport($cc, $b, 'PRESTADOR', null, null, null, 'financiero'))->array();
$pagosXls = array_filter(array_slice($filas, 5), fn($f) => in_array($f[1], ['PAGO', 'INSTRUMENTO'], true));
$conOpa = count(array_filter($pagosXls, fn($f) => str_starts_with((string) $f[2], 'OPA') || $f[3] === ''));
$fin = $cc->movimientosDosSaldos($b, 'PRESTADOR', null, null, CC::CRITERIO_RECEPCION, CC::VISTA_FINANCIERA);
echo "  resumen igual: " . ($re == $rf ? 'sí' : 'no') . " | renglones de pago en Excel " . count($pagosXls)
    . ", mal nombrados {$conOpa} | saldo final " . end($filas)[10] . " vs " . end($fin)['saldo_financiero'] . "\n";
$r[] = ($re == $rf && count($pagosXls) > 0 && $conOpa === 0 && abs(end($filas)[10] - end($fin)['saldo_financiero']) < 0.01);
echo $ok(end($r));

$c = count(array_filter($r));
echo "\n=== {$c}/" . count($r) . " OK " . ($c === count($r) ? '' : '<<< HAY FALLAS') . "\n";
