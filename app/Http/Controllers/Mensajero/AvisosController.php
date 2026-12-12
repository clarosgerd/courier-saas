<?php

namespace App\Http\Controllers\Mensajero;

use App\Http\Controllers\Controller;
use App\Support\Calendario\Calendario;
use App\Support\Mensajero\PuntajeMensajero;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * StageMESSENGER · MSG-17 Avisos y puntaje (F2).
 *
 * Avisos: los comunicados vigentes de la empresa y de sus sucursales, del más nuevo al más viejo, con
 * la marca de leído; `POST .../leido` la pone. Puntaje: puntos del mes, posición en el ranking de su
 * sucursal, entregas a tiempo, calificación promedio y las últimas calificaciones con comentario.
 */
#[Group('MSG-17 Avisos y puntaje', weight: 17)]
class AvisosController extends Controller
{
    public function avisos(Request $request): JsonResponse
    {
        $u = $request->user();
        $lista = $this->visibles($u)->leftJoin('comunicado_lectura as l', fn ($j) => $j->on('l.comunicado_id', '=', 'comunicado.id')->where('l.user_id', $u->id))
            ->orderByDesc('comunicado.importante')->orderByDesc('comunicado.publicado_en')->orderByDesc('comunicado.id')->limit(100)
            ->get(['comunicado.id', 'comunicado.titulo', 'comunicado.cuerpo', 'comunicado.importante', 'comunicado.publicado_en', 'l.leido_en']);

        return response()->json(['data' => [
            'no_leidos' => $lista->whereNull('leido_en')->count(),
            'avisos' => $lista->map(fn ($c) => ['id' => $c->id, 'titulo' => $c->titulo, 'cuerpo' => $c->cuerpo, 'importante' => (bool) $c->importante,
                'fecha' => Calendario::local($c->publicado_en), 'leido' => $c->leido_en !== null])->values(),
        ]]);
    }

    public function leido(Request $request, int $aviso): JsonResponse
    {
        $u = $request->user();
        if (! $this->visibles($u)->where('comunicado.id', $aviso)->exists()) {
            abort(404);
        }
        DB::table('comunicado_lectura')->insertOrIgnore(['comunicado_id' => $aviso, 'user_id' => $u->id, 'leido_en' => now()->format('Y-m-d H:i:s')]);

        return $this->avisos($request);
    }

    #[QueryParameter('mes', type: 'string', description: 'YYYY-MM (La Paz). Default el mes actual.')]
    public function puntaje(Request $request, PuntajeMensajero $puntaje): JsonResponse
    {
        $d = $request->validate(['mes' => ['sometimes', 'date_format:Y-m']]);

        return response()->json(['data' => $puntaje->delMensajero($request->user(), $d['mes'] ?? now()->setTimezone('America/La_Paz')->format('Y-m'))]);
    }

    /** Vigentes, publicados y de toda la empresa o de una de sus sucursales. */
    private function visibles($u)
    {
        $sucursales = $u->sucursales()->pluck('branches.id')->merge(DB::table('jornada')->where('user_id', $u->id)->where('estado', 'ABIERTA')->pluck('sucursal_id'))->unique()->all();
        $hoy = now()->setTimezone('America/La_Paz')->toDateString();

        return DB::table('comunicado')->where('comunicado.publicado_en', '<=', now()->format('Y-m-d H:i:s'))
            ->where(fn ($q) => $q->whereNull('comunicado.vigente_hasta')->orWhere('comunicado.vigente_hasta', '>=', $hoy))
            ->where(fn ($q) => $q->whereNull('comunicado.sucursal_id')->orWhereIn('comunicado.sucursal_id', $sucursales));
    }
}
