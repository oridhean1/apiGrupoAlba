<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Retención de IIBB por jurisdicción (R-00000728)
    |--------------------------------------------------------------------------
    |
    | Esta API sirve a Alba y a OSV (DB_DATABASE). Prendido, la orden de cobranza admite retenciones
    | de IIBB Buenos Aires y CABA además de Ganancias, y el Visor de Conciliación separa la
    | "Retención de Ingresos Brutos" en esas dos jurisdicciones. Sólo Alba lo pidió: en OSV queda
    | apagado y todo sigue como antes (sólo Ganancias y un único concepto de IIBB).
    */
    'retencion_iibb_jurisdiccion' => (bool) env('TES_RETENCION_IIBB_JURISDICCION', false),

];
