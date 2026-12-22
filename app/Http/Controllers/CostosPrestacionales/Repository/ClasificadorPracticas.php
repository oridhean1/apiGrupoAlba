<?php

namespace App\Http\Controllers\CostosPrestacionales\Repository;

/**
 * Asigna cada práctica a uno de los 20 tipos de prestación de Costos prestacionales
 * (R-00000755, copia del de OSPF).
 *
 * Esos tipos no existen en el sistema: se deducen del código de la práctica (los dos primeros
 * dígitos son el capítulo del nomenclador), de su nombre, de su sección, de la complejidad y del
 * tipo de trámite. Las reglas se aplican en orden y gana la primera. En Alba y OSV no existe
 * tb_practicas_agrupa, así que la complejidad alta no se puede marcar y llega siempre en false.
 *
 * El capítulo va antes que la sección porque hay muchas prácticas sin sección: todo el
 * nomenclador de Prestaciones Básicas, incluido el laboratorio.
 */
class ClasificadorPracticas
{
    public const CONSULTAS = 'Consultas médicas';
    public const LABORATORIO = 'Análisis clínicos y laboratorio';
    public const RADIOGRAFIAS = 'Radiografías';
    public const ECOGRAFIAS = 'Ecografías';
    public const IMAGENES = 'Diagnóstico por imágenes';
    public const RESONANCIAS = 'Resonancias magnéticas';
    public const TOMOGRAFIAS = 'Tomografías';
    public const KINESIOLOGIA = 'Kinesiología y rehabilitación';
    public const SALUD_MENTAL = 'Salud mental';
    public const OFTALMOLOGIA = 'Oftalmología';
    public const CARDIOLOGIA = 'Cardiología';
    public const ENDOSCOPIAS = 'Endoscopias';
    public const OTORRINO = 'Otorrinolaringología y fonoaudiología';
    public const ANATOMIA_PATOLOGICA = 'Anatomía patológica';
    public const GINECOLOGIA = 'Ginecología y obstetricia';
    public const NEUMONOLOGIA = 'Neumonología';
    public const CIRUGIAS = 'Cirugías';
    public const INTERNACION = 'Internación';
    public const ALTO_COSTO = 'Prácticas de alto costo';
    public const OTRAS = 'Otras prácticas médicas';

    public const CATEGORIAS = [
        self::CONSULTAS, self::LABORATORIO, self::RADIOGRAFIAS, self::ECOGRAFIAS, self::IMAGENES,
        self::RESONANCIAS, self::TOMOGRAFIAS, self::KINESIOLOGIA, self::SALUD_MENTAL, self::OFTALMOLOGIA,
        self::CARDIOLOGIA, self::ENDOSCOPIAS, self::OTORRINO, self::ANATOMIA_PATOLOGICA, self::GINECOLOGIA,
        self::NEUMONOLOGIA, self::CIRUGIAS, self::INTERNACION, self::ALTO_COSTO, self::OTRAS,
    ];

    /** tb_prestacion_medica_tipo_tramite */
    private const TRAMITE_CIRUGIA = [3, 8, 9];          // internación quirúrgica, cirugía programada y de urgencia
    private const TRAMITE_INTERNACION = [2, 4, 5, 7, 10, 11]; // 11: internación en guardia (solo existe en Alba)

    /** id_nomenclador del NBU (bioquímica). */
    private const NOMENCLADOR_NBU = 4;
    /** Laboratorio en Prestaciones Básicas (66), bioquímica (77) y hematología (23). */
    private const CAPITULOS_LABORATORIO = ['23', '66', '77'];
    /** Los capítulos 01 a 13 son quirúrgicos y van aparte. */
    private const CAPITULOS = [
        '15' => self::ANATOMIA_PATOLOGICA,
        '16' => self::CIRUGIAS,          // anestesia
        '17' => self::CARDIOLOGIA,
        '18' => self::ECOGRAFIAS,
        '20' => self::ENDOSCOPIAS,
        '22' => self::GINECOLOGIA,
        '25' => self::KINESIOLOGIA,
        '26' => self::IMAGENES,
        '28' => self::NEUMONOLOGIA,
        '29' => self::OTRAS,             // neurología
        '30' => self::OFTALMOLOGIA,
        '31' => self::OTORRINO,
        '33' => self::SALUD_MENTAL,
        '34' => self::IMAGENES,
        '36' => self::OTRAS,             // urología
        '40' => self::INTERNACION,       // terapia intensiva
        '41' => self::INTERNACION,       // cuidados especiales
        '43' => self::INTERNACION,
    ];
    /** Para los códigos que no siguen la numeración del Nomenclador Nacional: sección o nombre. */
    private const POR_TEXTO = [
        self::KINESIOLOGIA => '/REHABILITACION|KINESIO|KINESIC|FISIOTERAP|FISIOKINES/',
        self::SALUD_MENTAL => '/PSICOLOG|PSICOTERAP|PSIQUIATR|SALUD MENTAL/',
        self::ENDOSCOPIAS => '/ENDOSCOP|COLONOSCOP|GASTROENTEROLOG/',
        self::ANATOMIA_PATOLOGICA => '/ANATOMIA PATOLOGICA|CITOLOGIA EXFOLIATIVA/',
        self::CARDIOLOGIA => '/CARDIOLOG|ELECTROCARDIOGRAMA|ERGOMETR|HOLTER/',
        self::OTORRINO => '/OTORRINO|\bORL\b|AUDIOMETR|FONOAUDIOLOG/',
        self::GINECOLOGIA => '/GINECO|OBSTETRIC|COLPOSCOP/',
        self::NEUMONOLOGIA => '/NEUMONOLOG|ESPIROMETR/',
        self::OFTALMOLOGIA => '/OFTALMOLOG/',
    ];
    /** Es un estudio oftalmológico, no una tomografía computada. */
    private const OCT = '/COHERENCIA OPTICA|OPTICA DE COHERENCIA|\bOCT\b/';

    /**
     * @return array{0: string, 1: string} [tipo, regla aplicada]. La regla va en la hoja
     *                                     "Equivalencias" del Excel, para poder auditarla.
     */
    public function clasificar(
        ?string $codigo,
        ?string $nombre,
        ?string $seccion,
        ?string $clave,
        ?int $idNomenclador,
        bool $complejidadAlta,
        ?int $tramite
    ): array {
        $capitulo = $this->capitulo($codigo);
        $nombre = $this->normalizar($nombre);
        $seccion = $this->normalizar($seccion);
        $clave = trim((string)$clave);

        if (in_array($capitulo, self::CAPITULOS_LABORATORIO, true) || $idNomenclador === self::NOMENCLADOR_NBU
            || preg_match('/BIOQU|LABORATORIO|HEMATOLOG/', $seccion) || in_array($clave, ['66', '2301'], true)) {
            return [self::LABORATORIO, 'Laboratorio, bioquímica o hematología'];
        }
        if (preg_match('/RESONANCIA|\bRMN\b|R\.M\.N|\bRNM\b/', $nombre)) {
            return [self::RESONANCIAS, 'Nombre: resonancia'];
        }
        if (preg_match(self::OCT, $nombre)) {
            return [self::OFTALMOLOGIA, 'Nombre: tomografía de coherencia óptica'];
        }
        // ORTOPANTOMOGRAFIA es una radiografía panorámica
        if (preg_match('/(?<!PAN)TOMOGR?A?F|\bTAC\b|T\.A\.C|\bTC\b/', $nombre)) {
            return [self::TOMOGRAFIAS, 'Nombre: tomografía'];
        }
        if (preg_match('/ECOGRAF|DOPPLER|ECOCARDIO|ECO\s/', $nombre) || str_contains($seccion, 'ECOGRAF') || $clave === '1801') {
            return [self::ECOGRAFIAS, 'Ecografía o doppler'];
        }
        if (preg_match('/RADIOGRAF|\bRX\b|PANORAMICA|PANTOMOGRAF|TELERRADIOGRAF|SERIADA|ESPINOGRAMA/', $nombre)) {
            return [self::RADIOGRAFIAS, 'Nombre: radiografía'];
        }
        if (preg_match('/MAMOGRAF|DENSITOMETR|CENTELLOGRAF|GAMMAGRAF|\bPET\b|ANGIOGRAF|RADIOSCOP|COLANGIOGRAF|UROGRAF|SPECT/', $nombre)
            || preg_match('/RAYOS|MEDICINA NUCLEAR/', $seccion) || in_array($clave, ['3401', '2601'], true)) {
            return [self::IMAGENES, 'Rayos, medicina nuclear u otra imagen'];
        }
        if (preg_match('/RADIOTERAPIA|HEMODINAMIA|QUIMIOTERAPIA|DIALISIS|TRASPLANTE|PROTESIS/', $nombre)
            || (str_contains($nombre, 'IMPLANTE') && !preg_match('/LENTE|\bLIO\b|VITREO|INTRAOCULAR/', $nombre))
            || str_contains($seccion, 'TERAPIA RADIANTE') || $capitulo === '35' || in_array($clave, ['3501', '707'], true)) {
            return [self::ALTO_COSTO, 'Radioterapia, hemodinamia, diálisis, trasplante o implante'];
        }
        if (preg_match('/\bCONSULTA/', $nombre)) {
            return [self::CONSULTAS, 'Nombre: consulta'];
        }
        // "Asistencia en consultorio, domicilio e internación" no es internación: por eso el ^
        if (preg_match('/INTERNAC|TERAPIA INTENSIVA|\bUTI\b/', $nombre)
            || preg_match('/^INTERNACION|TERAPIA INTENSIVA|ADICIONALES AL UTI|UNIDAD CORONARIA|CUIDADOS ESPECIALES/', $seccion)
            || $clave === '4001') {
            return [self::INTERNACION, 'Internación o terapia intensiva'];
        }
        if ($clave === '4201') {
            return [self::CONSULTAS, 'Asistencia en consultorio'];
        }
        if (isset(self::CAPITULOS[$capitulo])) {
            return [self::CAPITULOS[$capitulo], "Capítulo {$capitulo} del nomenclador"];
        }
        if ($this->esQuirurgico($capitulo, $clave) || str_contains($seccion, 'CIRUG') || preg_match('/OPERACION|CIRUG|ECTOMIA|PLASTIA\b/', $nombre)) {
            return [self::CIRUGIAS, 'Capítulo o nombre quirúrgico'];
        }
        foreach (self::POR_TEXTO as $tipo => $patron) {
            if (preg_match($patron, $seccion) || preg_match($patron, $nombre)) {
                return [$tipo, 'Sección o nombre de la especialidad'];
            }
        }
        if (in_array($tramite, self::TRAMITE_CIRUGIA, true)) {
            return [self::CIRUGIAS, 'Trámite de cirugía'];
        }
        if (in_array($tramite, self::TRAMITE_INTERNACION, true)) {
            return [self::INTERNACION, 'Trámite de internación'];
        }
        if ($complejidadAlta) {
            return [self::ALTO_COSTO, 'Complejidad alta'];
        }

        return [self::OTRAS, 'Sin regla específica'];
    }

    /** Dos primeros dígitos de los códigos de 6 cifras del nomenclador (170101, P170101). */
    private function capitulo(?string $codigo): ?string
    {
        return preg_match('/^P?(\d{2})\d{4}$/', trim((string)$codigo), $m) ? $m[1] : null;
    }

    /** Capítulos 01 a 13 del Nomenclador Nacional. La clave los trae como 101 a 1399. */
    private function esQuirurgico(?string $capitulo, string $clave): bool
    {
        return ($capitulo !== null && (int)$capitulo >= 1 && (int)$capitulo <= 13)
            || (ctype_digit($clave) && (int)$clave >= 101 && (int)$clave <= 1399);
    }

    /** Mayúsculas y sin tildes, para que las reglas no dependan de cómo se cargó el texto. */
    private function normalizar(?string $texto): string
    {
        $texto = mb_strtoupper(trim((string)$texto), 'UTF-8');

        return strtr($texto, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N']);
    }
}
