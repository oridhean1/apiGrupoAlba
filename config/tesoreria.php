<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Retención de IIBB por jurisdicción (R-00000728)
    |--------------------------------------------------------------------------
    |
    | Esta API sirve a Alba y a OSV con el mismo código; sólo Alba pidió esto. Prendido, la orden de
    | cobranza admite retenciones de IIBB Buenos Aires y CABA además de Ganancias, y el Visor de
    | Conciliación separa la "Retención de Ingresos Brutos" en esas dos jurisdicciones.
    |
    | Se decide solo por la base (DB_DATABASE), sin tocar el .env de los servidores: apagado si es la
    | de OSV (dbosv en local, u979626107_osvsalud en producción), prendido en las demás (Alba). Con el
    | flag apagado todo sigue como antes. TES_RETENCION_IIBB_JURISDICCION=true/false lo fuerza si
    | algún día hace falta.
    */
    'retencion_iibb_jurisdiccion' => (bool) env(
        'TES_RETENCION_IIBB_JURISDICCION',
        !str_contains(strtolower((string) env('DB_DATABASE', '')), 'osv')
    ),

    /*
    |--------------------------------------------------------------------------
    | Conceptos SIRCREB y FCI abiertos (R-00000758)
    |--------------------------------------------------------------------------
    |
    | Sólo Alba. Prendido, SIRCREB se abre en CABA y Buenos Aires, y el Fondo común de inversión en
    | Banco Galicia, ICBC y BBVA, cada uno con su cuenta contable. Se decide por la base, igual que el
    | de arriba: apagado en OSV. TES_CONCEPTOS_SIRCREB_FCI_ABIERTOS=true/false lo fuerza.
    */
    'conceptos_sircreb_fci_abiertos' => (bool) env(
        'TES_CONCEPTOS_SIRCREB_FCI_ABIERTOS',
        !str_contains(strtolower((string) env('DB_DATABASE', '')), 'osv')
    ),

];
