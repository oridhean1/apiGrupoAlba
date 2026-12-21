<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Ocultar lo de las razones sociales inactivas
    |--------------------------------------------------------------------------
    |
    | Esta API sirve a Alba y a OSV con el mismo código; solo Alba pidió esto. Prendido, lo cargado
    | con una razón social inactiva (Configuración → Razones sociales) deja de aparecer en listados,
    | búsquedas, tableros y reportes: facturas, liquidaciones, órdenes de pago, pagos, asientos,
    | comprobantes de venta, órdenes de cobranza, cuentas bancarias, movimientos y extractos.
    | Lo que se abre por id (detalle de una OPA, historial, controles de duplicados, crons) no se
    | toca. Ver App\Http\Controllers\Utils\RazonesInactivas.
    |
    | Se decide solo por la base (DB_DATABASE), sin tocar el .env de los servidores: apagado si es la
    | de OSV (dbosv en local, u979626107_osvsalud en producción), prendido en las demás (Alba).
    | RAZONES_OCULTAR_INACTIVAS=true/false lo fuerza si algún día hace falta.
    */
    'ocultar_inactivas' => (bool) env(
        'RAZONES_OCULTAR_INACTIVAS',
        !str_contains(strtolower((string) env('DB_DATABASE', '')), 'osv')
    ),

];
