<?php

namespace App\Support\Air;

use App\Actions\Mostrador\AdmitirEnvioAction;
use App\Models\Branch;
use App\Models\Cliente;
use App\Models\Guia;
use App\Models\User;
use App\Models\Vuelo;
use App\Models\VueloReserva;
use App\Support\Calendario\Calendario;
use App\Support\ParametrosEmpresa;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageAIR · AIR-01 Aceptación en mostrador: recibir la carga de un expedidor y emitir la AWB
 * doméstica (guía tipo AWB con el prefijo de la empresa, `aereo.awb_prefijo`).
 *
 * Es la admisión del mostrador (precio, cobro, factura o crédito) en un aeropuerto de origen, con
 * retiro en el aeropuerto de destino, más lo propio de la carga aérea: tipo de carga (la mercancía
 * peligrosa no se acepta), naturaleza, instrucciones de manejo y, si se elige, la reserva en un vuelo
 * con capacidad libre. Sin inspección de seguridad aprobada (o expedidor conocido vigente) la AWB no
 * se puede confirmar en un vuelo (lo exige la base).
 */
class AceptacionAerea
{
    public const INSTRUCCIONES = ['FRAGIL' => 'Frágil', 'ESTE_LADO_ARRIBA' => 'Este lado arriba', 'REFRIGERAR' => 'Refrigerar', 'NO_APILAR' => 'No apilar'];

    public function __construct(private AdmitirEnvioAction $admision) {}

    /** "930-12345675": prefijo, número de 7 dígitos y dígito verificador. */
    public static function awb(Guia $g): string
    {
        return ($g->awb_prefijo ?? '000').'-'.str_pad((string) $g->numero, 7, '0', STR_PAD_LEFT).$g->digito_verif;
    }

    /** ¿Puede ir en un vuelo? Inspección aprobada o expedidor conocido vigente. */
    public static function habilitada(Guia $g): bool
    {
        return DB::table('inspeccion_seguridad')->where('guia_id', $g->id)->where('resultado', 'APROBADA')->exists()
            || DB::table('cliente')->where('id', $g->cliente_id)->where('expedidor_conocido', true)
                ->where(fn ($q) => $q->whereNull('expedidor_conocido_vence')->orWhere('expedidor_conocido_vence', '>=', Calendario::hoy()))->exists();
    }

    /** Vuelos programados de la ruta con cierre de carga por delante y capacidad libre para `$kg`. */
    public function vuelosSugeridos(int $origen, int $destino, float $kg): array
    {
        return Vuelo::where('origen_id', $origen)->where('destino_id', $destino)->where('estado', 'PROGRAMADO')
            ->where(fn ($q) => $q->whereNull('cierre_carga')->orWhere('cierre_carga', '>', now()->format('Y-m-d H:i:s')))
            ->orderBy('salida_prog')->limit(10)->get()
            ->map(fn (Vuelo $v) => VuelosAereos::resumen($v))
            ->filter(fn ($v) => $v['disponible_kg'] >= $kg)->values()->all();
    }

    public function validarCarga(string $tipoCarga): void
    {
        $t = DB::table('tipo_carga')->where('codigo', $tipoCarga)->first() ?? throw ValidationException::withMessages(['tipo_carga' => 'Tipo de carga desconocido.']);
        if ($t->prohibida_aerea) {
            throw ValidationException::withMessages(['tipo_carga' => "{$t->descripcion}: no se acepta en esta versión."]);
        }
    }

    /**
     * Emitir la AWB.
     *
     * @return array{guia: Guia, reserva: VueloReserva|null, cambio: float|null, requiere_inspeccion: bool}
     */
    public function emitir(array $d, Branch $origen, User $agente): array
    {
        $this->validarCarga($d['tipo_carga']);
        $destino = Branch::findOrFail($d['destino_id']);
        foreach ([$origen, $destino] as $b) {
            if ($b->tipo !== 'AEROPUERTO') {
                throw ValidationException::withMessages(['destino_id' => "{$b->name} no es un aeropuerto."]);
            }
        }
        $vuelo = isset($d['vuelo_id']) ? Vuelo::findOrFail($d['vuelo_id']) : null;
        $kg = (float) collect($d['piezas'])->sum('peso_kg');
        if ($vuelo) {
            $r = VuelosAereos::resumen($vuelo);
            if ($vuelo->origen_id !== $origen->id || $vuelo->destino_id !== $destino->id || $vuelo->estado !== 'PROGRAMADO') {
                throw ValidationException::withMessages(['vuelo_id' => 'Ese vuelo no es de esta ruta o ya no admite carga.']);
            }
            if ($r['disponible_kg'] < $kg) {
                throw ValidationException::withMessages(['vuelo_id' => "Sin capacidad en el vuelo {$vuelo->numero_vuelo}: quedan {$r['disponible_kg']} kg."]);
            }
        }
        $cliente = $this->expedidor($d);
        $prefijo = (string) ParametrosEmpresa::valor('aereo', 'awb_prefijo');

        return DB::transaction(function () use ($d, $origen, $destino, $agente, $vuelo, $kg, $cliente, $prefijo) {
            $r = $this->admision->admitir([
                'cliente_id' => $cliente->id, 'servicio_id' => $d['servicio_id'], 'modalidad_pago' => $d['modalidad_pago'], 'cobro' => $d['cobro'] ?? null,
                'factura' => $d['factura'] ?? null, 'retira_en_sucursal_id' => $destino->id,
                'destinatario' => ['nombre' => $d['consignatario']['nombre'], 'celular' => $d['consignatario']['celular'], 'documento' => $d['consignatario']['documento'],
                    'direccion' => "Retira en {$destino->name}"],
                'piezas' => $d['piezas'],
                'guia_extra' => ['tipo' => 'AWB', 'awb_prefijo' => $prefijo, 'tipo_carga' => $d['tipo_carga'], 'descripcion' => mb_substr($d['naturaleza'], 0, 200),
                    'instrucciones_manejo' => $d['instrucciones'] ?? null],
            ], $origen, $agente);
            $guia = $r['guia'];
            $reserva = $vuelo ? VueloReserva::create(['vuelo_id' => $vuelo->id, 'guia_id' => $guia->id, 'piezas' => $guia->total_piezas, 'peso_kg' => $kg,
                'volumen_m3' => VuelosAereos::volumen($guia), 'estado' => 'RESERVADA']) : null;

            return ['guia' => $guia, 'reserva' => $reserva, 'cambio' => $r['cambio'], 'requiere_inspeccion' => ! self::habilitada($guia)];
        });
    }

    /** El expedidor: uno existente o alta rápida (nombre, documento y celular). */
    private function expedidor(array $d): Cliente
    {
        if (! empty($d['cliente_id'])) {
            return Cliente::findOrFail($d['cliente_id']);
        }
        $n = $d['expedidor'];
        $corp = ($n['tipo_persona'] ?? 'NATURAL') === 'CORPORATIVO';
        $existente = Cliente::where($corp ? 'nit' : 'nro_documento', $n['documento'])->first();

        return $existente ?? Cliente::create(['tipo_persona' => $corp ? 'CORPORATIVO' : 'NATURAL', 'nombre' => $n['nombre'], 'celular' => $n['celular'] ?? null,
            $corp ? 'nit' : 'nro_documento' => $n['documento'], 'canal_alta' => 'MOSTRADOR']);
    }
}
