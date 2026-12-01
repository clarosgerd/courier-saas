<?php

namespace App\Support\Web;

use App\Models\BoxPaquete;
use App\Models\Guia;
use App\Models\Pieza;
use App\Models\Tenant;
use App\Support\Box\InteriorBox;
use App\Support\Plataforma\CruceEmpresas;
use Illuminate\Support\Facades\DB;

/**
 * StageWEB · TRK-01 Rastreo de envíos (sin cuenta, desde el sitio o el enlace de WhatsApp).
 *
 * Hasta 10 números a la vez (guía, código de pieza o, en empresas de casillero, el tracking de la
 * tienda o el código del paquete): tabla resumen y detalle con estado, origen → destino, fecha
 * estimada o de entrega, barra con los 6 pasos públicos, línea de tiempo pública y, en camino, la
 * posición del mensajero. Nunca teléfonos, CI ni direcciones; el receptor abreviado ("Ana F.").
 * Si el envío pasó por dos empresas de la plataforma (casillero → courier del interior), el detalle
 * trae los dos tramos en una sola línea de tiempo, cada uno con su empresa y solo estados públicos.
 */
class RastreoPublico
{
    /** Los 6 pasos públicos de la barra de progreso y los estados que caen en cada uno. */
    public const PASOS = [
        ['nombre' => 'Registrado', 'estados' => ['PRE', 'RAS']],
        ['nombre' => 'Recogido', 'estados' => ['REC']],
        ['nombre' => 'En proceso', 'estados' => ['ALO', 'CON', 'MIA']],
        ['nombre' => 'En tránsito', 'estados' => ['DES', 'VUE', 'HUB', 'ARR', 'ALD', 'EMB', 'ADU', 'LIB', 'TRF', 'CUS', 'DEV']],
        ['nombre' => 'En camino', 'estados' => ['RUT', 'NEN']],
        ['nombre' => 'Entregado', 'estados' => ['ENT']],
    ];

    public function __construct(private InteriorBox $interior) {}

    /** Resumen de varios números: guía, estado, destino, fecha estimada (o null si no se encontró). */
    public function buscar(array $numeros): array
    {
        return collect($numeros)->map(fn ($n) => trim((string) $n))->filter()->unique()->take(10)->map(function ($n) {
            $g = $this->guia($n);

            return ['buscado' => $n, 'encontrado' => (bool) $g, ...($g ? $this->resumen($g) : [])];
        })->values()->all();
    }

    public function detalle(string $numero): ?array
    {
        $g = $this->guia(trim($numero));
        if (! $g) {
            return null;
        }
        $piezas = Pieza::where('guia_id', $g->id)->orderBy('nro_pieza')->get(['codigo', 'estado']);
        $paso = $this->paso($g->estado);

        return $this->resumen($g) + [
            'receptor' => $g->estado === 'ENT' ? $this->abreviar(DB::table('intento_entrega')->where('guia_id', $g->id)->where('resultado', 'ENTREGADO')->latest('ocurrido_en')->value('receptor_nombre')
                ?? ($g->destinatario['nombre'] ?? null)) : null,
            'destinatario' => $this->abreviar($g->destinatario['nombre'] ?? null),
            /** 0 a 5: el paso actual de la barra de 6. */
            'paso_actual' => $paso, 'pasos' => array_column(self::PASOS, 'nombre'),
            'linea_de_tiempo' => $this->tramos($g),
            /** Varias piezas con estados distintos: la tabla por pieza. */
            'piezas' => $piezas->pluck('estado')->unique()->count() > 1
                ? $piezas->map(fn ($p) => ['codigo' => $p->codigo, 'estado' => $this->nombre($p->estado)])->values()->all() : null,
            'mensajero' => $g->estado === 'RUT' ? $this->mensajero($g) : null,
        ];
    }

    /** Rastreo por el token del envío encadenado (el enlace que comparte la empresa de origen). */
    public function encadenado(string $token): ?array
    {
        $e = DB::table('envio_encadenado')->where('token_publico', $token)->first();
        if (! $e) {
            return null;
        }
        $guia = $e->rol === 'ORIGEN' ? collect(json_decode($e->paquetes, true))->pluck('guia_id')->first() : $e->guia_id;

        return $guia ? $this->detalle((string) Guia::whereKey($guia)->value('numero')) ?? null : null;
    }

    private function guia(string $n): ?Guia
    {
        if (ctype_digit($n) && ($g = Guia::whereIn('tipo', ['COURRIER', 'BOX'])->where('numero', (int) $n)->first())) {
            return $g;
        }
        if ($p = Pieza::whereRaw('upper(codigo) = upper(?)', [$n])->first()) {
            return Guia::whereIn('tipo', ['COURRIER', 'BOX'])->find($p->guia_id);
        }
        // Casillero: el tracking de la tienda o el código del paquete.
        if (DB::getSchemaBuilder()->hasTable('box_paquete') && ($bp = BoxPaquete::whereNotNull('guia_id')->where(fn ($q) => $q->whereRaw('upper(tracking) = upper(?)', [$n])
            ->orWhereRaw('upper(codigo) = upper(?)', [$n]))->first())) {
            return Guia::find($bp->guia_id);
        }

        return null;
    }

    private function resumen(Guia $g): array
    {
        $g->loadMissing(['ciudadOrigen:id,nombre', 'ciudadDestino:id,nombre']);

        return [
            'numero' => (string) $g->numero, 'estado' => ['codigo' => $g->estado, 'nombre' => $this->nombre($g->estado)],
            'origen' => $g->ciudadOrigen?->nombre, 'destino' => $g->ciudadDestino?->nombre,
            'fecha_estimada' => $g->fecha_estimada ? substr((string) $g->getRawOriginal('fecha_estimada'), 0, 10) : null,
            'entregado_en' => $g->entregada_en ? str_replace(' ', 'T', substr((string) $g->getRawOriginal('entregada_en'), 0, 19)).'Z' : null,
        ];
    }

    /** Tramos de la línea de tiempo: la empresa actual y, si hubo envío encadenado, la otra. */
    private function tramos(Guia $g): array
    {
        $yo = ['empresa' => (string) (tenant('name') ?? tenant('id')), 'eventos' => $this->ordenar($this->interior->eventosPublicos([$g->id], ''))];
        if (! DB::getSchemaBuilder()->hasTable('envio_encadenado')) {
            return [$yo];
        }
        // Casillero (origen): el tramo de la courier que entrega al interior va después.
        $origen = DB::table('envio_encadenado')->where('rol', 'ORIGEN')->where('estado', 'ACEPTADO')
            ->whereRaw('paquetes @> ?::jsonb', [json_encode([['guia_id' => $g->id]])])->latest('id')->first();
        if ($origen && $origen->guia_contraparte_id && ($t = Tenant::find($origen->tenant_contraparte_id))) {
            return [$yo, ['empresa' => $origen->contraparte_nombre,
                'eventos' => $this->ordenar(CruceEmpresas::en($t, fn () => $this->interior->eventosPublicos([$origen->guia_contraparte_id], '')))]];
        }
        // Courier (destino): el tramo del casillero va antes.
        $destino = DB::table('envio_encadenado')->where('rol', 'DESTINO')->where('guia_id', $g->id)->first();
        if ($destino && ($t = Tenant::find($destino->tenant_contraparte_id))) {
            $eventos = CruceEmpresas::en($t, function () use ($destino) {
                $e = DB::table('envio_encadenado')->find($destino->contraparte_envio_id);

                return $e ? $this->interior->eventosPublicos(collect(json_decode($e->paquetes, true))->pluck('guia_id')->all(), '') : [];
            });

            return [['empresa' => $destino->contraparte_nombre, 'eventos' => $this->ordenar($eventos)], $yo];
        }

        return [$yo];
    }

    private function ordenar(array $eventos): array
    {
        return collect($eventos)->sortBy('ocurrido_en')->map(fn ($x) => ['estado' => $x['estado'], 'nombre' => $x['nombre'], 'ocurrido_en' => $x['ocurrido_en']])->values()->all();
    }

    private function mensajero(Guia $g): ?array
    {
        $u = DB::table('tarea')->join('users', 'users.id', '=', 'tarea.user_id')->where('tarea.guia_id', $g->id)->where('tarea.tipo', 'ENTREGA')
            ->whereIn('tarea.estado', ['ASIGNADA', 'EN_CAMINO'])->whereNotNull('users.ultima_posicion')->latest('tarea.id')
            ->first([DB::raw('ST_Y(users.ultima_posicion::geometry) as lat'), DB::raw('ST_X(users.ultima_posicion::geometry) as lng'), 'users.ultima_posicion_en']);

        return $u ? ['lat' => (float) $u->lat, 'lng' => (float) $u->lng, 'actualizado_en' => str_replace(' ', 'T', substr((string) $u->ultima_posicion_en, 0, 19)).'Z'] : null;
    }

    private function paso(string $estado): int
    {
        foreach (self::PASOS as $i => $p) {
            if (in_array($estado, $p['estados'], true)) {
                return $i;
            }
        }

        return 0;
    }

    private function nombre(string $codigo): string
    {
        return (string) (DB::table('estado_tracking')->where('codigo', $codigo)->value('nombre_publico') ?? $codigo);
    }

    /** "Ana Fernández López" → "Ana F.". */
    private function abreviar(?string $nombre): ?string
    {
        $p = preg_split('/\s+/', trim((string) $nombre)) ?: [];

        return $p && $p[0] !== '' ? $p[0].(isset($p[1]) ? ' '.mb_strtoupper(mb_substr($p[1], 0, 1)).'.' : '') : null;
    }
}
