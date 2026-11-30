<?php

namespace App\Support\Air;

use App\Models\Branch;
use App\Models\Vuelo;
use App\Support\ParametrosEmpresa;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageAIR · AIR-03 Vuelos: alta, cambios, importación de la programación (CSV) y estado.
 *
 * Los estados CERRADO, DESPEGADO y ARRIBADO los ponen el cierre del vuelo (AIR-06) y la llegada
 * (AIR-07); acá solo se cancela o se vuelve a programar. Cancelar libera las reservas: sus AWB
 * vuelven a la columna "sin vuelo" de AIR-04.
 */
class ProgramacionVuelos
{
    public const COLUMNAS_CSV = ['numero_vuelo', 'fecha', 'origen', 'destino', 'salida', 'llegada', 'matricula', 'capacidad_kg', 'capacidad_m3', 'cierre_carga'];

    /** Normaliza los datos de la API (horas locales o ISO) a lo que se guarda. */
    public function datos(array $d, ?Vuelo $actual = null): array
    {
        $salida = $d['salida_prog'] ?? null;
        $out = collect($d)->only(['numero_vuelo', 'origen_id', 'destino_id', 'matricula', 'capacidad_kg', 'capacidad_m3'])->all();
        if (isset($out['numero_vuelo'])) {
            $out['numero_vuelo'] = strtoupper(str_replace(' ', '', $out['numero_vuelo']));
        }
        foreach (['salida_prog', 'llegada_prog', 'cierre_carga'] as $c) {
            if (array_key_exists($c, $d)) {
                $out[$c] = VuelosAereos::aUtc($d[$c]);
            }
        }
        if ($salida !== null) {
            $out['fecha'] = $d['fecha'] ?? VuelosAereos::fechaLocal($salida);
            if (! array_key_exists('cierre_carga', $d) && ! $actual?->getRawOriginal('cierre_carga')) {
                $out['cierre_carga'] = Carbon::parse($out['salida_prog'])->subMinutes((int) ParametrosEmpresa::valor('aereo', 'cierre_carga_minutos'))->format('Y-m-d H:i:s');
            }
        }

        return $out;
    }

    public function crear(array $d): Vuelo
    {
        $datos = $this->datos($d);
        $this->validar($datos);

        return Vuelo::create($datos + ['estado' => 'PROGRAMADO']);
    }

    public function actualizar(Vuelo $v, array $d): Vuelo
    {
        if ($v->estado !== 'PROGRAMADO') {
            throw ValidationException::withMessages(['vuelo' => "El vuelo {$v->numero_vuelo} está {$v->estado}: ya no se modifica."]);
        }
        $datos = $this->datos($d, $v);
        $this->validar($datos + ['salida_prog' => $v->getRawOriginal('salida_prog'), 'llegada_prog' => $v->getRawOriginal('llegada_prog'),
            'origen_id' => $v->origen_id, 'destino_id' => $v->destino_id, 'numero_vuelo' => $v->numero_vuelo, 'fecha' => substr((string) $v->getRawOriginal('fecha'), 0, 10)], $v);
        if (isset($datos['capacidad_kg']) || isset($datos['capacidad_m3'])) {
            $r = VuelosAereos::resumen($v);
            $usado = $r['reservado_kg'] + $r['confirmado_kg'];
            if (isset($datos['capacidad_kg']) && (float) $datos['capacidad_kg'] < $usado) {
                throw ValidationException::withMessages(['capacidad_kg' => "Ya hay {$usado} kg asignados: desembarcá carga antes de bajar la capacidad."]);
            }
            if (isset($datos['capacidad_m3']) && $datos['capacidad_m3'] !== null && (float) $datos['capacidad_m3'] < $r['ocupado_m3']) {
                throw ValidationException::withMessages(['capacidad_m3' => "Ya hay {$r['ocupado_m3']} m³ asignados."]);
            }
        }
        $v->update($datos);

        return $v->refresh();
    }

    /** Cancelar (libera las reservas) o volver a programar un vuelo cancelado. */
    public function cambiarEstado(Vuelo $v, string $estado): array
    {
        $permitido = ['CANCELADO' => ['PROGRAMADO'], 'PROGRAMADO' => ['CANCELADO']];
        if (! in_array($v->estado, $permitido[$estado] ?? [], true)) {
            throw ValidationException::withMessages(['estado' => "No se pasa de {$v->estado} a {$estado} acá (el cierre y el despegue son de AIR-06; la llegada, de AIR-07)."]);
        }

        return DB::transaction(function () use ($v, $estado) {
            $liberadas = $estado === 'CANCELADO'
                ? DB::table('vuelo_reserva')->where('vuelo_id', $v->id)->whereIn('estado', ['RESERVADA', 'CONFIRMADA'])->update(['estado' => 'CANCELADA'])
                : 0;
            $v->update(['estado' => $estado]);

            return ['vuelo' => $v->refresh(), 'reservas_liberadas' => $liberadas];
        });
    }

    /**
     * Importar la programación. Columnas (con encabezado, separador "," o ";"): numero_vuelo, fecha,
     * origen y destino (abreviatura del aeropuerto), salida y llegada ("20:00" del día del vuelo, o
     * fecha y hora; si la llegada es antes de la salida, es del día siguiente), matricula,
     * capacidad_kg, capacidad_m3, cierre_carga (opcional). Hora local de Bolivia. Si el vuelo ya
     * existe (número y fecha) y sigue programado, se actualiza.
     *
     * @return array{creados: int, actualizados: int, errores: list<array{linea: int, error: string}>}
     */
    public function importar(string $contenido): array
    {
        $contenido = preg_replace('/^\xEF\xBB\xBF/', '', $contenido);
        $lineas = preg_split('/\r\n|\r|\n/', trim($contenido));
        $sep = substr_count($lineas[0] ?? '', ';') > substr_count($lineas[0] ?? '', ',') ? ';' : ',';
        $cab = array_map(fn ($c) => strtolower(trim($c)), str_getcsv(array_shift($lineas) ?? '', $sep, '"', ''));
        if ($faltan = array_diff(['numero_vuelo', 'fecha', 'origen', 'destino', 'salida', 'llegada', 'capacidad_kg'], $cab)) {
            throw ValidationException::withMessages(['archivo' => 'Faltan columnas: '.implode(', ', $faltan).'.']);
        }
        $aeropuertos = Branch::where('tipo', 'AEROPUERTO')->pluck('id', 'abreviatura')->mapWithKeys(fn ($id, $abr) => [strtoupper($abr) => $id]);
        $res = ['creados' => 0, 'actualizados' => 0, 'errores' => []];
        foreach ($lineas as $i => $linea) {
            if (trim($linea) === '') {
                continue;
            }
            $f = array_combine($cab, array_pad(array_slice(array_map('trim', str_getcsv($linea, $sep, '"', '')), 0, count($cab)), count($cab), ''));
            try {
                $d = $this->filaCsv($f, $aeropuertos->all());
                $existente = Vuelo::where('numero_vuelo', $d['numero_vuelo'])->whereDate('fecha', $d['fecha'])->first();
                if ($existente) {
                    $this->actualizar($existente, $d);
                    $res['actualizados']++;
                } else {
                    $this->crear($d);
                    $res['creados']++;
                }
            } catch (ValidationException $e) {
                $res['errores'][] = ['linea' => $i + 2, 'error' => collect($e->errors())->flatten()->implode(' ')];
            }
        }

        return $res;
    }

    private function filaCsv(array $f, array $aeropuertos): array
    {
        $err = fn ($m) => throw ValidationException::withMessages(['archivo' => $m]);
        $fecha = rescue(fn () => Carbon::parse($f['fecha'])->toDateString(), null, false) ?? $err("Fecha inválida: {$f['fecha']}.");
        $hora = function (string $v, string $col) use ($fecha, $err) {
            if ($v === '') {
                return null;
            }
            $completa = preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $v) ? "{$fecha} {$v}" : $v;

            return rescue(fn () => Carbon::parse($completa)->format('Y-m-d H:i:s'), null, false) ?? $err("{$col} inválida: {$v}.");
        };
        $salida = $hora($f['salida'], 'Salida') ?? $err('Falta la salida.');
        $llegada = $hora($f['llegada'], 'Llegada') ?? $err('Falta la llegada.');
        if ($llegada <= $salida && preg_match('/^\d{1,2}:\d{2}/', $f['llegada'])) {
            $llegada = Carbon::parse($llegada)->addDay()->format('Y-m-d H:i:s');
        }
        $cierre = $hora($f['cierre_carga'] ?? '', 'Cierre de carga');
        if ($cierre && $cierre > $salida) {
            $cierre = Carbon::parse($cierre)->subDay()->format('Y-m-d H:i:s');
        }
        foreach (['origen', 'destino'] as $c) {
            isset($aeropuertos[strtoupper($f[$c])]) || $err("No hay aeropuerto {$f[$c]}.");
        }
        is_numeric($f['capacidad_kg']) && (float) $f['capacidad_kg'] > 0 || $err('Capacidad en kg inválida.');

        return array_filter([
            'numero_vuelo' => $f['numero_vuelo'], 'fecha' => $fecha, 'origen_id' => $aeropuertos[strtoupper($f['origen'])], 'destino_id' => $aeropuertos[strtoupper($f['destino'])],
            'salida_prog' => $salida, 'llegada_prog' => $llegada, 'matricula' => ($f['matricula'] ?? '') ?: null, 'capacidad_kg' => (float) $f['capacidad_kg'],
            'capacidad_m3' => is_numeric($f['capacidad_m3'] ?? null) ? (float) $f['capacidad_m3'] : null, 'cierre_carga' => $cierre,
        ], fn ($v) => $v !== null);
    }

    private function validar(array $d, ?Vuelo $actual = null): void
    {
        if ($d['origen_id'] == $d['destino_id']) {
            throw ValidationException::withMessages(['destino_id' => 'El destino tiene que ser otro aeropuerto.']);
        }
        if (Branch::whereIn('id', [$d['origen_id'], $d['destino_id']])->where('tipo', 'AEROPUERTO')->count() !== 2) {
            throw ValidationException::withMessages(['origen_id' => 'Origen y destino tienen que ser aeropuertos.']);
        }
        if (substr((string) $d['llegada_prog'], 0, 19) <= substr((string) $d['salida_prog'], 0, 19)) {
            throw ValidationException::withMessages(['llegada_prog' => 'La llegada tiene que ser después de la salida.']);
        }
        if (! empty($d['cierre_carga']) && substr((string) $d['cierre_carga'], 0, 19) > substr((string) $d['salida_prog'], 0, 19)) {
            throw ValidationException::withMessages(['cierre_carga' => 'El cierre de carga es antes de la salida.']);
        }
        if (Vuelo::where('numero_vuelo', $d['numero_vuelo'])->whereDate('fecha', $d['fecha'])->when($actual, fn ($q) => $q->where('id', '!=', $actual->id))->exists()) {
            throw ValidationException::withMessages(['numero_vuelo' => "Ya existe el vuelo {$d['numero_vuelo']} del {$d['fecha']}."]);
        }
    }
}
