<?php

namespace App\Support\Cli;

use App\Models\Cliente;
use App\Models\ClienteUsuario;
use App\Models\Contacto;
use App\Models\Direccion;
use App\Models\VentanaRecojo;
use App\Support\Calendario\Calendario;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * StageCLI · CLI-14 Libreta: direcciones propias del cliente (recojo) y de sus destinatarios.
 * En un corporativo, todos los usuarios del NIT comparten la libreta. La zona de reparto la completa
 * el trigger de `direccion` a partir del punto (`fn_zona_de_punto`).
 *
 * Una dirección es del cliente (`cliente_id`) o de un destinatario (`contacto_id`), nunca de los dos
 * (CHECK `direccion_pertenece_check`): las de destinatarios llegan al cliente por su contacto.
 */
class LibretaCliente
{
    /** Reglas de una dirección (`$prefijo` para anidarla, ej. `direccion.`). */
    public static function reglas(bool $crear, bool $deDestinatario, string $prefijo = ''): array
    {
        $req = $crear ? 'required' : 'sometimes';

        return [
            "{$prefijo}alias" => ['sometimes', 'nullable', 'string', 'max:60'],
            "{$prefijo}ciudad_id" => [$req, 'integer', Rule::exists('ciudad', 'id')->where('activo', true)],
            "{$prefijo}calle" => [$req, 'string', 'max:200'],
            "{$prefijo}numero" => ['sometimes', 'nullable', 'string', 'max:20'],
            "{$prefijo}piso_depto" => ['sometimes', 'nullable', 'string', 'max:40'],
            "{$prefijo}zona_barrio" => ['sometimes', 'nullable', 'string', 'max:80'],
            // La referencia ("puerta verde") es obligatoria donde se entrega.
            "{$prefijo}referencia" => [$deDestinatario && $crear ? 'required' : 'sometimes', 'nullable', 'string', 'max:500'],
            "{$prefijo}lat" => [$req, 'numeric', 'between:-90,90'],
            "{$prefijo}lng" => [$req, 'numeric', 'between:-180,180'],
            "{$prefijo}predeterminada" => ['sometimes', 'boolean'],
            "{$prefijo}sirve_recojo" => ['sometimes', 'boolean'],
            "{$prefijo}contacto_sitio" => ['sometimes', 'nullable', 'string', 'max:150'],
            "{$prefijo}celular_sitio" => ['sometimes', 'nullable', 'string', 'max:20'],
            "{$prefijo}horario_recepcion" => ['sometimes', 'nullable', 'array', 'max:7'],
            "{$prefijo}horario_recepcion.*.dias" => ['required', 'array', 'min:1'],
            "{$prefijo}horario_recepcion.*.dias.*" => ['integer', 'between:1,7', 'distinct'],
            "{$prefijo}horario_recepcion.*.desde" => ['required', 'date_format:H:i'],
            "{$prefijo}horario_recepcion.*.hasta" => ['required', 'date_format:H:i'],
        ];
    }

    /** "hasta" después de "desde" en cada fila del horario. */
    public static function validarHorario(Validator $v, string $prefijo = ''): void
    {
        foreach ((array) data_get($v->getData(), "{$prefijo}horario_recepcion", []) as $i => $fila) {
            if (is_array($fila) && isset($fila['desde'], $fila['hasta']) && (string) $fila['hasta'] <= (string) $fila['desde']) {
                $v->errors()->add("{$prefijo}horario_recepcion.{$i}.hasta", 'El horario termina antes de empezar.');
            }
        }
    }

    /** Crea o edita una dirección del cliente (propia, o de un destinatario si viene `$contacto`). */
    public function guardar(Cliente $cliente, ?ClienteUsuario $autor, array $d, ?Direccion $direccion = null, ?Contacto $contacto = null): Direccion
    {
        return DB::transaction(function () use ($cliente, $autor, $d, $direccion, $contacto) {
            $datos = collect($d)->only([
                'alias', 'ciudad_id', 'calle', 'numero', 'piso_depto', 'zona_barrio', 'referencia', 'predeterminada',
                'sirve_recojo', 'contacto_sitio', 'celular_sitio', 'horario_recepcion',
            ])->all();
            if (isset($d['lat'], $d['lng'])) {
                $datos['punto'] = [$d['lng'], $d['lat']];
            }
            if (isset($datos['horario_recepcion'])) {
                $datos['horario_recepcion'] = collect($datos['horario_recepcion'])->map(fn ($f) => [
                    'dias' => collect($f['dias'])->map(fn ($x) => (int) $x)->unique()->sort()->values()->all(),
                    'desde' => $f['desde'], 'hasta' => $f['hasta'],
                ])->values()->all();
            }
            $deDestinatario = $contacto !== null || $direccion?->contacto_id !== null;
            if ($deDestinatario) {
                $datos['sirve_recojo'] = false; // las de destinatarios no son puntos de recojo del cliente
            }

            $contactoId = $contacto?->id ?? $direccion?->contacto_id;
            // Una sola predeterminada (índices únicos ux_direccion_pred_*): se desmarca la anterior antes.
            if ($datos['predeterminada'] ?? false) {
                $this->mismasDirecciones($cliente, $contactoId)->when($direccion, fn ($q) => $q->whereKeyNot($direccion->id))
                    ->update(['predeterminada' => false]);
            }

            if ($direccion) {
                $direccion->update($datos);
            } else {
                $direccion = Direccion::create($datos + [
                    'cliente_id' => $contacto ? null : $cliente->id,
                    'cliente_usuario_id' => $autor?->id,
                    'contacto_id' => $contacto?->id,
                    'sirve_recojo' => ! $deDestinatario,
                    // La primera de la libreta (o del destinatario) queda como predeterminada.
                    'predeterminada' => $datos['predeterminada'] ?? ! $this->mismasDirecciones($cliente, $contactoId)->exists(),
                ]);
            }

            return $direccion;
        });
    }

    /** Con coordenadas: las propias del cliente, o las del destinatario `$contactoId` (ya verificado). */
    public function consulta(Cliente $cliente, ?int $contactoId = null): Builder
    {
        return $this->conGeo()->when($contactoId,
            fn ($q, $id) => $q->where('contacto_id', $id),
            fn ($q) => $q->where('cliente_id', $cliente->id)->whereNull('contacto_id'));
    }

    /** Cualquier dirección del cliente: propia o de uno de sus destinatarios. */
    public function delCliente(Cliente $cliente): Builder
    {
        return Direccion::query()->where(fn ($q) => $q->where('cliente_id', $cliente->id)
            ->orWhereIn('contacto_id', Contacto::where('cliente_id', $cliente->id)->select('id')));
    }

    public function conCoordenadas(Direccion $d): Direccion
    {
        return $this->conGeo()->findOrFail($d->id);
    }

    /** Si se borró la predeterminada, pasa a serlo la más antigua que quede. */
    public function reasignarPredeterminada(Cliente $cliente, Direccion $borrada): void
    {
        if ($borrada->predeterminada) {
            $this->mismasDirecciones($cliente, $borrada->contacto_id)->orderBy('id')->first()?->update(['predeterminada' => true]);
        }
    }

    public function json(Direccion $d, bool $conVentanas = false): array
    {
        return [
            'id' => $d->id,
            'alias' => $d->alias,
            'ciudad' => $d->ciudad ? ['id' => $d->ciudad->id, 'nombre' => $d->ciudad->nombre] : null,
            'calle' => $d->calle, 'numero' => $d->numero, 'piso_depto' => $d->piso_depto, 'zona_barrio' => $d->zona_barrio,
            'referencia' => $d->referencia,
            'lat' => isset($d->lat) ? (float) $d->lat : null,
            'lng' => isset($d->lng) ? (float) $d->lng : null,
            /** Zona de reparto detectada por el punto (null = fuera de cobertura). */
            'zona' => $d->zonaReparto ? ['id' => $d->zonaReparto->id, 'codigo' => $d->zonaReparto->codigo, 'nombre' => $d->zonaReparto->nombre, 'es_extendida' => (bool) $d->zonaReparto->es_extendida] : null,
            'predeterminada' => (bool) $d->predeterminada,
            'sirve_recojo' => (bool) $d->sirve_recojo,
            'contacto_sitio' => $d->contacto_sitio, 'celular_sitio' => $d->celular_sitio,
            /** @var list<array{dias: list<int>, desde: string, hasta: string}>|null */
            'horario_recepcion' => $d->horario_recepcion,
            'tiene_foto' => (bool) $d->foto_url,
            'tiene_audio' => (bool) $d->audio_url,
            ...($conVentanas ? ['ventanas_recojo' => $this->ventanas($d)] : []),
        ];
    }

    /**
     * Ventanas de recojo que asignó el courier a esa dirección (o a todas las del cliente), solo
     * lectura: "Recojo fijo: Lun, Mié, Vie 16:00–17:00".
     *
     * @return list<array{id: int, tipo: string, dias_semana: list<int>, hora_desde: string, hora_hasta: string}>
     */
    public function ventanas(Direccion $d): array
    {
        return VentanaRecojo::where('cliente_id', $d->cliente_id)->where('activa', true)
            ->where(fn ($q) => $q->where('direccion_id', $d->id)->orWhereNull('direccion_id'))
            ->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>=', Calendario::hoy()))
            ->orderBy('hora_desde')->get()
            ->map(fn (VentanaRecojo $v) => [
                'id' => $v->id, 'tipo' => $v->tipo, 'dias_semana' => $v->dias_semana,
                'hora_desde' => substr((string) $v->hora_desde, 0, 5), 'hora_hasta' => substr((string) $v->hora_hasta, 0, 5),
            ])->values()->all();
    }

    private function mismasDirecciones(Cliente $cliente, ?int $contactoId): Builder
    {
        return Direccion::query()->when($contactoId,
            fn ($q, $id) => $q->where('contacto_id', $id),
            fn ($q) => $q->where('cliente_id', $cliente->id)->whereNull('contacto_id'));
    }

    private function conGeo(): Builder
    {
        return Direccion::query()->with(['ciudad:id,nombre', 'zonaReparto:id,codigo,nombre,es_extendida'])
            ->select('direccion.*')->selectRaw('ST_Y(punto::geometry) as lat, ST_X(punto::geometry) as lng');
    }
}
