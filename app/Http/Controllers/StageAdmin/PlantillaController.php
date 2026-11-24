<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Models\Notificacion;
use App\Models\PlantillaNotificacion;
use App\Support\Notificaciones\EventosNotificacion;
use App\Support\Notificaciones\NotificadorGuia;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * StageADMIN · ADM-15 Plantillas de WhatsApp y notificaciones (solo admin).
 *
 * Una plantilla por evento (canal WhatsApp). El texto usa {nombre}, {guia}, {ventana}, {enlace};
 * en Meta la plantilla tiene que tener las mismas variables como {{1}}, {{2}}… en ese orden
 * (`variables_meta` lo muestra). Solo se envían plantillas activas y APROBADAS en Meta.
 */
#[Group('ADM-15 Plantillas de WhatsApp y notificaciones', weight: 15)]
class PlantillaController extends Controller
{
    /** Lista por evento: plantilla (o null si no está configurada) + estadística. */
    public function index(): JsonResponse
    {
        $plantillas = PlantillaNotificacion::where('canal', 'WHATSAPP')->get()->keyBy('evento');
        $stats = Notificacion::whereIn('plantilla_id', $plantillas->pluck('id'))
            ->groupBy('plantilla_id', 'estado')->selectRaw('plantilla_id, estado, count(*) as n, sum(clics) as clics')->get()
            ->groupBy('plantilla_id');

        return response()->json([
            'data' => collect(EventosNotificacion::EVENTOS)->map(function ($def, $evento) use ($plantillas, $stats) {
                $p = $plantillas[$evento] ?? null;

                return [
                    'evento' => $evento,
                    'nombre' => $def['nombre'],
                    'descripcion' => $def['descripcion'],
                    'se_dispara_automaticamente' => $def['automatico'],
                    'plantilla' => $p ? $this->json($p) : null,
                    'estadistica' => $p ? $this->estadistica($stats[$p->id] ?? collect()) : null,
                ];
            })->values(),
            'meta' => ['variables' => collect(EventosNotificacion::VARIABLES)->map(fn ($d, $v) => ['variable' => "{{$v}}", 'descripcion' => $d])->values()],
        ]);
    }

    /** Crear o editar la plantilla de un evento. */
    #[BodyParameter('cuerpo', type: 'string', description: 'Texto con {nombre}, {guia}, {ventana}, {enlace}. Obligatorio al crear.')]
    #[BodyParameter('plantilla_ext', type: 'string|null', description: 'Nombre de la plantilla aprobada en Meta (minúsculas, números, _).')]
    #[BodyParameter('idioma', type: 'string')]
    #[BodyParameter('botones', type: 'list<array{tipo: string, texto: string, url?: string}>|null', description: 'Hasta 3. tipo RESPUESTA o URL.')]
    #[BodyParameter('estado_meta', type: '\'BORRADOR\'|\'PENDIENTE\'|\'APROBADA\'|\'RECHAZADA\'', description: 'Solo se envían las APROBADAS.')]
    #[BodyParameter('activa', type: 'bool')]
    #[Response(200, description: 'Plantilla del evento (201 al crear).', type: 'array{data: array{id: int, plantilla_ext: string|null, idioma: string, cuerpo: string, botones: list<array{tipo: string, texto: string, url?: string}>, estado_meta: string, activa: bool, se_envia: bool, variables_meta: list<array{meta: string, variable: string}>, actualizada_en: string|null}}')]
    public function guardar(Request $request, string $evento): JsonResponse
    {
        $this->exigirEvento($evento);
        $plantilla = PlantillaNotificacion::firstOrNew(['evento' => $evento, 'canal' => 'WHATSAPP']);
        $req = $plantilla->exists ? 'sometimes' : 'required';

        $validator = validator($request->all(), [
            'plantilla_ext' => ['sometimes', 'nullable', 'string', 'max:80', 'regex:/^[a-z0-9_]+$/'],
            'idioma' => ['sometimes', 'string', 'max:10'],
            'cuerpo' => [$req, 'string', 'max:1024'],
            'botones' => ['sometimes', 'nullable', 'array', 'max:3'],
            'botones.*.tipo' => ['required', Rule::in(['RESPUESTA', 'URL'])],
            'botones.*.texto' => ['required', 'string', 'max:25'],
            'botones.*.url' => ['required_if:botones.*.tipo,URL', 'nullable', 'string', 'max:2000'],
            'estado_meta' => ['sometimes', Rule::in(['BORRADOR', 'PENDIENTE', 'APROBADA', 'RECHAZADA'])],
            'activa' => ['sometimes', 'boolean'],
        ], [
            'plantilla_ext.regex' => 'El nombre de la plantilla en Meta va en minúsculas, números y guion bajo (ej. guia_en_camino).',
            'botones.max' => 'Meta permite hasta 3 botones.',
        ], ['plantilla_ext' => 'nombre de la plantilla en Meta', 'cuerpo' => 'texto']);

        $validator->after(function (Validator $v) use ($request, $plantilla) {
            $cuerpo = (string) $request->input('cuerpo', $plantilla->cuerpo);
            if ($desconocidas = EventosNotificacion::variablesDesconocidas($cuerpo)) {
                $v->errors()->add('cuerpo', 'Variables que no existen: {'.implode('}, {', $desconocidas).'}. Se pueden usar: {'.implode('}, {', array_keys(EventosNotificacion::VARIABLES)).'}.');
            }
            if ($request->input('estado_meta') === 'APROBADA' && ! $request->input('plantilla_ext', $plantilla->plantilla_ext)) {
                $v->errors()->add('plantilla_ext', 'Para marcarla como aprobada, indicá el nombre con que Meta aprobó la plantilla.');
            }
        });

        $plantilla->fill($validator->validate())->save();

        return response()->json(['data' => $this->json($plantilla->fresh())], $plantilla->wasRecentlyCreated ? 201 : 200);
    }

    /** Vista previa con datos de ejemplo (o el texto que se está editando). */
    #[BodyParameter('cuerpo', type: 'string', description: 'Texto a previsualizar; si no viene, el guardado.')]
    public function vistaPrevia(Request $request, string $evento): JsonResponse
    {
        $this->exigirEvento($evento);
        $cuerpo = (string) $request->input('cuerpo', PlantillaNotificacion::where(['evento' => $evento, 'canal' => 'WHATSAPP'])->value('cuerpo'));
        if ($cuerpo === '') {
            throw ValidationException::withMessages(['cuerpo' => 'Escribí el texto de la plantilla.']);
        }
        $ejemplo = EventosNotificacion::ejemplo();

        return response()->json(['data' => [
            'texto' => EventosNotificacion::renderizar($cuerpo, $ejemplo),
            'variables_meta' => collect(EventosNotificacion::variablesEnOrden($cuerpo))->values()
                ->map(fn ($var, $i) => ['meta' => '{{'.($i + 1).'}}', 'variable' => "{{$var}}", 'ejemplo' => $ejemplo[$var]]),
        ]]);
    }

    /** "Enviar prueba" a un celular con datos de ejemplo (la plantilla tiene que estar aprobada en Meta). */
    public function probar(Request $request, string $evento): JsonResponse
    {
        $this->exigirEvento($evento);
        $datos = $request->validate(['celular' => ['required', 'string', 'max:20']]);
        $plantilla = PlantillaNotificacion::where(['evento' => $evento, 'canal' => 'WHATSAPP'])->first();
        if (! $plantilla?->plantilla_ext || $plantilla->estado_meta !== 'APROBADA') {
            throw ValidationException::withMessages(['plantilla' => 'La plantilla tiene que estar aprobada en Meta (y con su nombre) para poder enviarla.']);
        }

        $notificacion = (new NotificadorGuia)->enviar($plantilla, $datos['celular'], EventosNotificacion::ejemplo());

        return response()->json(['data' => ['notificacion_id' => $notificacion->id, 'estado' => $notificacion->fresh()->estado, 'error' => $notificacion->fresh()->error]], 202);
    }

    private function exigirEvento(string $evento): void
    {
        if (! array_key_exists($evento, EventosNotificacion::EVENTOS)) {
            abort(404, 'Evento desconocido.');
        }
    }

    private function estadistica($filas): array
    {
        $n = fn (array $estados) => (int) $filas->whereIn('estado', $estados)->sum('n');

        return [
            'enviados' => $n(['ENVIADA', 'ENTREGADA', 'LEIDA']),
            'entregados' => $n(['ENTREGADA', 'LEIDA']),
            'leidos' => $n(['LEIDA']),
            'fallidos' => $n(['FALLIDA']),
            'clics' => (int) $filas->sum('clics'),
        ];
    }

    private function json(PlantillaNotificacion $p): array
    {
        return [
            'id' => $p->id,
            'plantilla_ext' => $p->plantilla_ext,
            'idioma' => $p->idioma,
            'cuerpo' => $p->cuerpo,
            'botones' => $p->botones ?? [],
            'estado_meta' => $p->estado_meta,
            'activa' => (bool) $p->activa,
            'se_envia' => $p->activa && $p->estado_meta === 'APROBADA' && $p->plantilla_ext,
            'variables_meta' => collect(EventosNotificacion::variablesEnOrden($p->cuerpo))->values()->map(fn ($var, $i) => ['meta' => '{{'.($i + 1).'}}', 'variable' => "{{$var}}"]),
            'actualizada_en' => $p->updated_at?->toIso8601String(),
        ];
    }
}
