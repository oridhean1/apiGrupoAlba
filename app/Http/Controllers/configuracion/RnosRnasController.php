<?php

namespace App\Http\Controllers\configuracion;

use App\Models\ObrasSocialesModelo;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as RoutingController;
use Illuminate\Validation\Rule;

/**
 * Gestión RNOS/RNAS (Configuraciones): ABM del listado de obras sociales (tb_obras_sociales).
 * Es el listado que usan el "RNOS anterior" de Comercial y el RNOS/RNAS de la baja por opción.
 * No hay borrado: la baja es desactivar, porque los registros quedan referenciados en el padrón.
 */
class RnosRnasController extends RoutingController
{
    public function getLista()
    {
        return ObrasSocialesModelo::orderByRaw('TRIM(denominacion)')->get();
    }

    /** Solo activas: alimenta el desplegable de la baja por opción. */
    public function getListaActivas()
    {
        return ObrasSocialesModelo::where('activo', 1)->orderByRaw('TRIM(denominacion)')->get(['id_obra', 'rnos', 'denominacion', 'sigla']);
    }

    public function getId($id)
    {
        return ObrasSocialesModelo::where('id_obra', $id)->first();
    }

    public function save(Request $request)
    {
        $request->merge([
            'rnos' => trim((string) $request->rnos),
            'denominacion' => trim((string) $request->denominacion),
            'sigla' => trim((string) $request->sigla),
        ]);

        $request->validate([
            'rnos' => [
                'required', 'max:7',
                Rule::unique('tb_obras_sociales', 'rnos')->ignore($request->id_obra ?: null, 'id_obra'),
            ],
            'denominacion' => 'required|max:200',
            'sigla' => 'nullable|max:20',
        ], [
            'rnos.required' => 'Ingrese el RNOS/RNAS.',
            'rnos.max' => 'El RNOS/RNAS no puede tener más de 7 caracteres.',
            'rnos.unique' => 'Ya existe una obra social con ese RNOS/RNAS.',
            'denominacion.required' => 'Ingrese el nombre de la obra social.',
            'denominacion.max' => 'El nombre no puede tener más de 200 caracteres.',
            'sigla.max' => 'La sigla no puede tener más de 20 caracteres.',
        ]);

        $datos = [
            'rnos' => $request->rnos,
            'denominacion' => mb_strtoupper($request->denominacion),
            'sigla' => mb_strtoupper($request->sigla ?? ''),
        ];

        if ($request->id_obra) {
            $item = ObrasSocialesModelo::find($request->id_obra);
            if (!$item) {
                return response()->json(['message' => 'RNOS/RNAS no encontrado'], 404);
            }
            $item->update($datos);
            return response()->json(['message' => 'RNOS/RNAS actualizado correctamente'], 200);
        }

        ObrasSocialesModelo::create($datos + ['activo' => 1]);
        return response()->json(['message' => 'RNOS/RNAS registrado correctamente'], 200);
    }

    public function updateEstado(Request $request)
    {
        ObrasSocialesModelo::where('id_obra', $request->id)->update(['activo' => $request->activo ? 1 : 0]);
        return response()->json(['message' => 'Estado cambiado correctamente'], 200);
    }
}
