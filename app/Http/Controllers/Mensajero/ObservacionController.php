<?php

namespace App\Http\Controllers\Mensajero;

use App\Http\Controllers\Controller;
use App\Models\Pieza;
use App\Models\Tarea;
use App\Support\Log\Observaciones;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * StageMESSENGER · MSG-19 Observar envío: avisar que un envío está mal confeccionado, al recogerlo o
 * al armar el minidespacho de recolección.
 *
 * Pieza (leída o elegida), tipo de observación, foto obligatoria y detalle (texto y, si quiere, nota
 * de voz). La pieza queda "Observada" en el minidespacho y aparece en la bandeja de LOG-17.
 */
#[Group('MSG-19 Observar envío', weight: 19)]
class ObservacionController extends Controller
{
    public function __construct(private Observaciones $obs) {}

    /** Los tipos de observación (botones grandes). */
    public function tipos(): JsonResponse
    {
        return response()->json(['data' => collect(Observaciones::TIPOS)->map(fn ($n, $c) => ['codigo' => $c, 'nombre' => $n])->values()]);
    }

    /** Observar una pieza (multipart: `foto` obligatoria, `nota_voz` opcional). */
    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'pieza_id' => ['nullable', 'required_without:codigo', 'uuid'], 'codigo' => ['nullable', 'string', 'max:40'],
            'tipo' => ['required', Rule::in(array_keys(Observaciones::TIPOS))], 'detalle' => ['required', 'string', 'max:1000'],
            'foto' => ['required', 'image', 'max:8192'], 'nota_voz' => ['nullable', 'file', 'mimes:mp3,m4a,ogg,oga,wav,aac,webm', 'max:10240'],
        ]);
        $p = isset($d['pieza_id']) ? Pieza::find($d['pieza_id']) : Pieza::leida($d['codigo'])->first();
        $u = $request->user();
        // De sus tareas (recojo o entrega) o de su minidespacho de recolección abierto.
        $md = $p ? DB::table('minidespacho')->join('jornada', 'jornada.id', '=', 'minidespacho.jornada_id')->where('minidespacho.user_id', $u->id)
            ->where('minidespacho.tipo', 'RECOLECCION')->where('jornada.estado', 'ABIERTA')->value('minidespacho.id') : null;
        $mia = $p && (Tarea::where('user_id', $u->id)->where(fn ($q) => $q->where('guia_id', $p->guia_id)
            ->orWhereIn('solicitud_id', DB::table('solicitud_recojo_guia')->where('guia_id', $p->guia_id)->select('solicitud_id')))->exists()
            || ($md && DB::table('minidespacho_item')->where('minidespacho_id', $md)->where('pieza_id', $p->id)->exists()));
        if (! $mia) {
            abort(response()->json(['message' => 'Esa pieza no es de tus tareas.', 'codigo' => 'NO_ES_TUYA'], 404));
        }
        $enMd = $md && DB::table('minidespacho_item')->where('minidespacho_id', $md)->where('pieza_id', $p->id)->exists();
        $o = $this->obs->crear($p, 'MENSAJERO', $d['tipo'], $d['detalle'], $request->file('foto'), $u, $enMd ? $md : null, $request->file('nota_voz'));

        return response()->json(['data' => ['id' => $o->id, 'pieza' => $p->codigo, 'mensaje' => 'Observación enviada a la oficina']], 201);
    }
}
