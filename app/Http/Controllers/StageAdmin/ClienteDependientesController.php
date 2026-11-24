<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\ClienteUsuario;
use App\Models\VentanaRecojo;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * StageADMIN · ADM-10, pestañas de la ficha del cliente que se editan acá:
 * - Usuarios del NIT (solo corporativos): empleados con carnet, celular y si pueden enviar a crédito.
 * - Ventanas de recojo: FIJO (recojo programado diario, exige dirección) o A_DEMANDA (el cliente
 *   solo puede pedir recojos dentro de ellas -- lo valida el trigger de `solicitud_recojo`).
 *   `fn_generar_recojos_programados()` arma los recojos de las FIJO.
 */
#[Group('ADM-10 Clientes', weight: 10)]
class ClienteDependientesController extends Controller
{
    // ---- Usuarios del NIT ------------------------------------------------------------------

    #[Response(200, description: 'Usuario del NIT (201 al crear).', type: 'array{data: array{id: int, nombre: string, tipo_documento_codigo: string|null, nro_documento: string|null, celular: string|null, area: string|null, ciudad_id: int|null, puede_credito: bool, es_admin: bool, activo: bool}}')]
    public function guardarUsuario(Request $request, Cliente $cliente, ?ClienteUsuario $usuario = null): JsonResponse
    {
        if ($cliente->tipo_persona !== 'CORPORATIVO') {
            throw ValidationException::withMessages(['cliente' => 'Solo un cliente corporativo tiene usuarios dependientes.']);
        }
        if ($usuario && $usuario->cliente_id !== $cliente->id) {
            abort(404);
        }

        $req = $usuario ? 'sometimes' : 'required';
        $datos = $request->validate([
            'nombre' => [$req, 'string', 'max:120'],
            'tipo_documento_codigo' => ['sometimes', 'nullable', Rule::exists('tipo_documento', 'codigo')],
            'nro_documento' => ['sometimes', 'nullable', 'string', 'max:20'],
            'celular' => ['sometimes', 'nullable', 'string', 'max:20'],
            'area' => ['sometimes', 'nullable', 'string', 'max:80'],
            'ciudad_id' => ['sometimes', 'nullable', Rule::exists('ciudad', 'id')],
            'puede_credito' => ['sometimes', 'boolean'],
            'es_admin' => ['sometimes', 'boolean'],
            'activo' => ['sometimes', 'boolean'],
        ], [], ['tipo_documento_codigo' => 'tipo de documento', 'nro_documento' => 'número de documento']);

        $usuario
            ? $usuario->update($datos)
            : $usuario = $cliente->clienteUsuarios()->create($datos);

        return response()->json(['data' => $usuario->fresh()->only([
            'id', 'nombre', 'tipo_documento_codigo', 'nro_documento', 'celular', 'area', 'ciudad_id', 'puede_credito', 'es_admin', 'activo',
        ])], $request->isMethod('post') ? 201 : 200);
    }

    // ---- Ventanas de recojo ----------------------------------------------------------------

    #[BodyParameter('tipo', type: '\'FIJO\'|\'A_DEMANDA\'', description: 'FIJO = recojo programado diario (exige dirección).')]
    #[BodyParameter('direccion_id', type: 'int|null', description: 'Dirección del cliente; null = todas (solo A_DEMANDA).')]
    #[BodyParameter('dias_semana', type: 'list<int>', description: '1 = lunes ... 7 = domingo.')]
    #[BodyParameter('hora_desde', type: 'string', description: 'HH:MM')]
    #[BodyParameter('hora_hasta', type: 'string', description: 'HH:MM; al menos 30 minutos después de hora_desde.')]
    #[BodyParameter('user_id', type: 'int|null', description: 'Mensajero habitual (usuario con rol mensajero).')]
    #[BodyParameter('vigente_desde', type: 'string', description: 'Fecha YYYY-MM-DD.')]
    #[BodyParameter('vigente_hasta', type: 'string|null', description: 'Fecha YYYY-MM-DD.')]
    #[BodyParameter('activa', type: 'bool')]
    #[Response(200, description: 'Ventana de recojo (201 al crear).', type: 'array{data: array{id: int, tipo: string, direccion: array{id: int, texto: string}|null, dias_semana: list<int>, hora_desde: string, hora_hasta: string, mensajero_habitual: array{id: int, nombre: string}|null, vigente_desde: string|null, vigente_hasta: string|null, activa: bool}}')]
    public function guardarVentana(Request $request, Cliente $cliente, ?VentanaRecojo $ventana = null): JsonResponse
    {
        if ($ventana && $ventana->cliente_id !== $cliente->id) {
            abort(404);
        }

        $req = $ventana ? 'sometimes' : 'required';
        $validator = validator($request->all(), [
            'tipo' => [$req, Rule::in(['FIJO', 'A_DEMANDA'])],
            'direccion_id' => ['sometimes', 'nullable', 'integer', Rule::exists('direccion', 'id')->where('cliente_id', $cliente->id)->whereNull('deleted_at')],
            'dias_semana' => [$req, 'array', 'min:1', 'max:7'],
            'dias_semana.*' => ['integer', 'between:1,7', 'distinct'],
            'hora_desde' => [$req, 'date_format:H:i'],
            'hora_hasta' => [$req, 'date_format:H:i'],
            'user_id' => ['sometimes', 'nullable', 'integer', Rule::exists('users', 'id')->where('role', 'mensajero')],
            'vigente_desde' => ['sometimes', 'date'],
            'vigente_hasta' => ['sometimes', 'nullable', 'date'],
            'activa' => ['sometimes', 'boolean'],
        ], [
            'direccion_id.exists' => 'La dirección no es de este cliente.',
            'user_id.exists' => 'El mensajero habitual tiene que ser un usuario con rol mensajero.',
        ], ['user_id' => 'mensajero habitual', 'direccion_id' => 'dirección']);

        // Valores efectivos (lo que viene o lo que ya tenía) para las reglas cruzadas.
        $valor = fn (string $campo) => $request->has($campo) ? $request->input($campo) : $ventana?->{$campo};
        $validator->after(function (Validator $v) use ($valor) {
            $desde = substr((string) $valor('hora_desde'), 0, 5);
            $hasta = substr((string) $valor('hora_hasta'), 0, 5);
            if ($desde && $hasta && strtotime("1970-01-01 {$hasta}") < strtotime("1970-01-01 {$desde}") + 30 * 60) {
                $v->errors()->add('hora_hasta', 'La ventana tiene que durar al menos 30 minutos.');
            }
            if ($valor('tipo') === 'FIJO' && ! $valor('direccion_id')) {
                $v->errors()->add('direccion_id', 'Una ventana fija necesita la dirección donde se recoge todos los días.');
            }
            $vigDesde = $valor('vigente_desde');
            $vigHasta = $valor('vigente_hasta');
            if ($vigDesde && $vigHasta && strtotime((string) $vigHasta) < strtotime((string) $vigDesde)) {
                $v->errors()->add('vigente_hasta', 'La vigencia termina antes de empezar.');
            }
        });
        $datos = $validator->validate();

        if (isset($datos['dias_semana'])) {
            $datos['dias_semana'] = collect($datos['dias_semana'])->map(fn ($d) => (int) $d)->unique()->sort()->values()->all();
        }

        if ($ventana) {
            $ventana->update($datos);
        } else {
            $ventana = $cliente->ventanasRecojo()->create($datos + ['asignada_por' => $request->user()->id]);
        }

        return response()->json(['data' => self::ventanaJson($ventana->fresh(['direccion:id,alias,calle', 'user:id,name']))], $request->isMethod('post') ? 201 : 200);
    }

    public static function ventanaJson(VentanaRecojo $v): array
    {
        return [
            'id' => $v->id,
            'tipo' => $v->tipo,
            'direccion' => $v->direccion ? ['id' => $v->direccion->id, 'texto' => $v->direccion->alias ?: $v->direccion->calle] : null, // null = todas
            'dias_semana' => $v->dias_semana,
            'hora_desde' => substr((string) $v->hora_desde, 0, 5),
            'hora_hasta' => substr((string) $v->hora_hasta, 0, 5),
            'mensajero_habitual' => $v->user ? ['id' => $v->user->id, 'nombre' => $v->user->name] : null,
            'vigente_desde' => $v->vigente_desde?->toDateString(),
            'vigente_hasta' => $v->vigente_hasta?->toDateString(),
            'activa' => (bool) $v->activa,
        ];
    }
}
