<?php

namespace App\Support\Box;

use App\Jobs\SendWhatsAppPlantilla;
use App\Models\BoxPaquete;
use App\Models\BoxTarifa;
use App\Models\Branch;
use App\Models\Casillero;
use App\Models\Ciudad;
use App\Models\Guia;
use App\Models\Pieza;
use App\Models\Prealerta;
use App\Models\RangoNumeracion;
use App\Models\User;
use App\Support\Notificaciones\NotificadorGuia;
use App\Support\ParametrosEmpresa;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * StageBOX · Recepción en Miami y paquetes sin identificar.
 *
 * Se escanea el tracking de la tienda: si hay prealerta, el paquete es de ese casillero; si no, se
 * puede indicar el código BOX que trae la etiqueta. Se pesa, se mide, se fotografía (paquete y
 * etiqueta, obligatorias) y se calcula el cobrable y el importe (USD y Bs) con la tarifa del
 * casillero. Cada paquete toma su número (UBB-B00000001-1/1: sigla de la empresa, B, 8 dígitos y la
 * pieza) para el sticker. Con el casillero suspendido o cerrado no se asigna: va a sin identificar. Con cliente, nace su guía BOX (en el warehouse, estado MIA, por cobrar al retirar) y sale
 * el WhatsApp BOX_RECIBIDO; sin cliente queda SIN_IDENTIFICAR hasta que se asigna a un casillero
 * (o se devuelve a la tienda).
 */
class RecepcionBox
{
    public function __construct(private NotificadorGuia $notificador) {}

    /** Lo que encuentra el escaneo: prealerta pendiente por tracking, o casillero por su código. */
    public function buscar(string $q): array
    {
        $q = trim($q);
        $pre = Prealerta::with('casillero.cliente:id,nombre')->whereRaw('upper(tracking) = upper(?)', [$q])->where('estado', 'PENDIENTE')->first();
        if ($pre) {
            return ['encontrado' => 'PREALERTA', 'prealerta' => Casilleros::prealertaJson($pre), 'casillero' => Casilleros::json($pre->casillero)];
        }
        $c = Casillero::whereRaw('upper(codigo) = upper(?)', [$q])->first();
        if ($c) {
            return ['encontrado' => 'CASILLERO', 'prealerta' => null, 'casillero' => Casilleros::json($c)];
        }
        $ya = BoxPaquete::whereRaw('upper(tracking) = upper(?)', [$q])->where('estado', '<>', 'DEVUELTO')->value('codigo');

        return ['encontrado' => null, 'prealerta' => null, 'casillero' => null, 'ya_recibido' => $ya];
    }

    public function recibir(Branch $warehouse, array $d, UploadedFile $fotoPaquete, UploadedFile $fotoEtiqueta, User $u): BoxPaquete
    {
        if ($warehouse->tipo !== 'WAREHOUSE') {
            throw ValidationException::withMessages(['sucursal_id' => "{$warehouse->name} no es un warehouse."]);
        }
        $tracking = trim($d['tracking']);
        if ($ya = BoxPaquete::whereRaw('upper(tracking) = upper(?)', [$tracking])->where('estado', '<>', 'DEVUELTO')->value('codigo')) {
            throw ValidationException::withMessages(['tracking' => "Ese tracking ya se recibió ({$ya})."]);
        }
        $pre = isset($d['prealerta_id']) ? Prealerta::where('estado', 'PENDIENTE')->findOrFail($d['prealerta_id'])
            : Prealerta::whereRaw('upper(tracking) = upper(?)', [$tracking])->where('estado', 'PENDIENTE')->first();
        $casillero = $pre?->casillero ?? (! empty($d['casillero']) ? $this->casilleroPorCodigo($d['casillero']) : null);
        if (! empty($d['sin_identificar'])) {
            // "Enviar a sin identificar": el operador no lo asigna ahora (p. ej. casillero suspendido).
            [$pre, $casillero] = [null, null];
        } elseif ($casillero && $casillero->estado !== 'ACTIVO') {
            abort(response()->json(['message' => "El casillero {$casillero->codigo} está ".mb_strtolower($casillero->estado).': envialo a sin identificar.',
                'codigo' => 'CASILLERO_NO_ACTIVO', 'errors' => ['casillero' => ["El casillero {$casillero->codigo} está ".mb_strtolower($casillero->estado).'.']]], 422));
        }
        $tarifa = $this->tarifa($d['tarifa_id'] ?? null, $casillero);
        $cot = CotizadorBox::cobrar((float) $d['peso_kg'], $d['largo_cm'] ?? null, $d['ancho_cm'] ?? null, $d['alto_cm'] ?? null, $tarifa);
        $numero = RangoNumeracion::reservarNumero('BOX', $warehouse->id);
        $codigo = (tenant()?->siglaOperativa() ?? 'BOX').'-B'.str_pad((string) $numero, 8, '0', STR_PAD_LEFT).'-1/1';
        $fotos = ['paquete' => $fotoPaquete->store("box/paquetes/{$codigo}", 'local'), 'etiqueta' => $fotoEtiqueta->store("box/paquetes/{$codigo}", 'local')];

        $p = DB::transaction(function () use ($warehouse, $d, $tracking, $pre, $casillero, $tarifa, $cot, $numero, $codigo, $fotos, $u) {
            $p = BoxPaquete::create([
                'numero' => $numero, 'codigo' => $codigo, 'sucursal_id' => $warehouse->id, 'tracking' => $tracking, 'etiqueta_nombre' => $d['etiqueta_nombre'] ?? null,
                'tienda' => $d['tienda'] ?? $pre?->tienda, 'contenido' => $d['contenido'] ?? $pre?->contenido, 'valor_usd' => $d['valor_usd'] ?? $pre?->valor_usd,
                'categoria' => $d['categoria'] ?? $pre?->categoria ?? 'NORMAL', 'peso_kg' => $d['peso_kg'], 'largo_cm' => $d['largo_cm'] ?? null, 'ancho_cm' => $d['ancho_cm'] ?? null,
                'alto_cm' => $d['alto_cm'] ?? null, 'peso_volumetrico_kg' => $cot['peso_volumetrico_kg'], 'peso_cobrable_kg' => $cot['peso_cobrable_kg'], 'tarifa_id' => $tarifa->id,
                'usd_kg' => $cot['usd_kg'], 'importe_usd' => $cot['importe_usd'], 'tipo_cambio' => $cot['tipo_cambio'], 'importe_bs' => $cot['importe_bs'], 'fotos' => $fotos,
                'estado' => 'SIN_IDENTIFICAR', 'observaciones' => $d['observaciones'] ?? null, 'recibido_en' => now()->format('Y-m-d H:i:s'), 'recibido_por' => $u->id,
            ]);
            if ($casillero) {
                $this->identificar($p, $casillero, $pre, $u);
            }

            return $p->refresh();
        });
        $this->avisar($p);

        return $p;
    }

    /** Asignar a un casillero un paquete sin identificar (con su prealerta, si la cargó tarde). */
    public function asignar(BoxPaquete $p, string $casillero, ?int $prealertaId, User $u): BoxPaquete
    {
        if ($p->estado !== 'SIN_IDENTIFICAR') {
            throw ValidationException::withMessages(['paquete' => "El paquete {$p->codigo} ya está identificado o descartado."]);
        }
        $c = $this->casilleroPorCodigo($casillero);
        if ($c->estado !== 'ACTIVO') {
            throw ValidationException::withMessages(['casillero' => "El casillero {$c->codigo} está ".mb_strtolower($c->estado).'.']);
        }
        $pre = $prealertaId ? Prealerta::where('casillero_id', $c->id)->where('estado', 'PENDIENTE')->findOrFail($prealertaId) : null;
        DB::transaction(function () use ($p, $c, $pre, $u) {
            // La tarifa del casillero, si la tiene: recalcula el importe.
            $tarifa = $this->tarifa(null, $c);
            $cot = CotizadorBox::cobrar((float) $p->peso_kg, $p->largo_cm ? (float) $p->largo_cm : null, $p->ancho_cm ? (float) $p->ancho_cm : null, $p->alto_cm ? (float) $p->alto_cm : null, $tarifa);
            $p->update(['tarifa_id' => $tarifa->id, 'peso_volumetrico_kg' => $cot['peso_volumetrico_kg'], 'peso_cobrable_kg' => $cot['peso_cobrable_kg'], 'usd_kg' => $cot['usd_kg'],
                'importe_usd' => $cot['importe_usd'], 'tipo_cambio' => $cot['tipo_cambio'], 'importe_bs' => $cot['importe_bs'],
                'tienda' => $p->tienda ?? $pre?->tienda, 'contenido' => $p->contenido ?? $pre?->contenido, 'valor_usd' => $p->valor_usd ?? $pre?->valor_usd]);
            $this->identificar($p, $c, $pre, $u);
        });
        $p->refresh();
        $this->avisar($p);

        return $p;
    }

    /** "Devolver a la tienda" un paquete que nadie reclamó. */
    public function devolver(BoxPaquete $p, string $motivo): BoxPaquete
    {
        if ($p->estado !== 'SIN_IDENTIFICAR') {
            throw ValidationException::withMessages(['paquete' => 'Solo se devuelve a la tienda un paquete sin identificar.']);
        }
        $p->update(['estado' => 'DEVUELTO', 'observaciones' => trim(($p->observaciones ? "{$p->observaciones}\n" : '')."Devuelto a la tienda: {$motivo}")]);

        return $p;
    }

    /** Casilleros activos cuyo cliente se parece al nombre de la etiqueta ("J. PEREZ" → Pérez). */
    public function posibles(BoxPaquete $p): array
    {
        $palabras = collect(preg_split('/[^\p{L}]+/u', (string) $p->etiqueta_nombre))->filter(fn ($w) => mb_strlen($w) >= 3)->values();
        if ($palabras->isEmpty()) {
            return [];
        }

        return Casillero::with('cliente:id,nombre,celular')->where('estado', 'ACTIVO')
            ->whereHas('cliente', fn ($q) => $q->where(fn ($w) => $palabras->each(fn ($x) => $w->orWhereRaw("translate(nombre, 'áéíóúüñÁÉÍÓÚÜÑ', 'aeiouunAEIOUUN') ilike ?", ['%'.Str::ascii($x).'%']))))
            ->limit(20)->get()->map(fn (Casillero $c) => ['casillero' => $c->codigo, 'cliente' => $c->cliente?->nombre, 'celular' => $c->cliente?->celular])->all();
    }

    /** "Avisar a clientes posibles": WhatsApp a esos clientes para que reclamen el paquete. */
    public function avisarPosibles(BoxPaquete $p, array $codigos): int
    {
        $n = 0;
        foreach (Casillero::with('cliente')->whereIn('codigo', $codigos)->get() as $c) {
            if ($c->cliente?->celular) {
                SendWhatsAppPlantilla::dispatch($c->cliente->celular, 'plantilla_box_paquete_sin_identificar', [(string) $c->cliente->nombre, $p->tracking, $p->codigo]);
                $n++;
            }
        }

        return $n;
    }

    /** Paquetes sin identificar del warehouse, con su antigüedad (los más viejos primero). */
    public function sinIdentificar(int $sucursalId): array
    {
        $urgente = (int) ParametrosEmpresa::valor('box', 'dias_urgente_sin_identificar');
        $hoy = now()->setTimezone('America/La_Paz')->startOfDay();

        return BoxPaquete::where('sucursal_id', $sucursalId)->where('estado', 'SIN_IDENTIFICAR')->orderBy('recibido_en')->orderBy('id')->get()
            ->map(function (BoxPaquete $p) use ($urgente, $hoy) {
                $dias = (int) Carbon::parse(substr((string) $p->getRawOriginal('recibido_en'), 0, 19), 'UTC')->setTimezone('America/La_Paz')->startOfDay()->diffInDays($hoy);

                return self::json($p) + ['dias' => $dias, 'urgente' => $dias >= $urgente];
            })->values()->all();
    }

    public static function json(BoxPaquete $p): array
    {
        $p->loadMissing(['casillero.cliente:id,nombre']);

        return [
            'id' => $p->id, 'codigo' => $p->codigo, 'estado' => $p->estado, 'identificado' => $p->guia_id !== null, 'guia_id' => $p->guia_id,
            'casillero' => $p->casillero?->codigo, 'cliente' => $p->casillero?->cliente?->nombre, 'prealerta_id' => $p->prealerta_id,
            'tracking' => $p->tracking, 'etiqueta_nombre' => $p->etiqueta_nombre, 'tienda' => $p->tienda, 'contenido' => $p->contenido,
            'valor_usd' => $p->valor_usd !== null ? (float) $p->valor_usd : null, 'categoria' => $p->categoria,
            'peso_kg' => (float) $p->peso_kg, 'medidas_cm' => $p->largo_cm ? [(float) $p->largo_cm, (float) $p->ancho_cm, (float) $p->alto_cm] : null,
            'peso_volumetrico_kg' => $p->peso_volumetrico_kg !== null ? (float) $p->peso_volumetrico_kg : null, 'peso_cobrable_kg' => (float) $p->peso_cobrable_kg,
            'usd_kg' => (float) $p->usd_kg, 'importe_usd' => (float) $p->importe_usd, 'tipo_cambio' => $p->tipo_cambio !== null ? (float) $p->tipo_cambio : null,
            'importe_bs' => $p->importe_bs !== null ? (float) $p->importe_bs : null,
            'recibido_en' => str_replace(' ', 'T', substr((string) $p->getRawOriginal('recibido_en'), 0, 19)).'Z',
            /** Lo que se le dice al cliente (el WhatsApp sale si la plantilla BOX_RECIBIDO está aprobada). */
            'mensaje_cliente' => $p->guia_id ? 'Tu paquete'.($p->tienda ? " de {$p->tienda}" : '').' llegó a Miami: '.self::detalle($p).'. Te avisaremos cuando salga hacia Bolivia.' : null,
        ];
    }

    /** Sticker ZPL (4 × 6") para el paquete. */
    public static function zpl(BoxPaquete $p): string
    {
        $p->loadMissing(['casillero.cliente:id,nombre', 'casillero.sucursalDestino:id,name']);
        $txt = fn (?string $s) => str_replace(['^', '~'], '', mb_strtoupper((string) $s));

        return "^XA^CI28^PW812^LL1218\n"
            .'^FO40,40^A0N,60,60^FD'.$txt($p->casillero?->codigo ?? 'SIN IDENTIFICAR')."^FS\n"
            .'^FO40,120^A0N,40,40^FD'.$txt($p->casillero?->cliente?->nombre ?? $p->etiqueta_nombre)."^FS\n"
            .'^FO40,175^A0N,36,36^FD'.$txt($p->casillero?->sucursalDestino?->name ?? '')."^FS\n"
            .'^FO40,260^BY3^BCN,200,Y,N,N^FD'.$p->codigo."^FS\n"
            .'^FO40,560^A0N,34,34^FDTRACKING: '.$txt($p->tracking)."^FS\n"
            .'^FO40,610^A0N,34,34^FD'.number_format((float) $p->peso_cobrable_kg, 1, ',', '.').' KG COBRABLE · '.$txt($p->categoria)."^FS\n"
            ."^XZ\n";
    }

    private static function detalle(BoxPaquete $p): string
    {
        return number_format((float) $p->peso_cobrable_kg, 1, ',', '.').' kg · USD '.number_format((float) $p->importe_usd, 2, ',', '.');
    }

    /** Crea la guía BOX (en el warehouse, por cobrar al retirar) y deja la prealerta recibida. */
    private function identificar(BoxPaquete $p, Casillero $c, ?Prealerta $pre, User $u): Guia
    {
        $c->loadMissing(['cliente']);
        $destino = Branch::find($c->sucursal_destino_id)
            ?? throw ValidationException::withMessages(['casillero' => "El casillero {$c->codigo} no tiene sucursal de destino."]);
        $warehouse = Branch::findOrFail($p->sucursal_id);
        $g = Guia::create([
            'numero' => $p->numero, 'tipo' => 'BOX', 'canal' => 'MOSTRADOR', 'estado' => 'MIA', 'cliente_id' => $c->cliente_id,
            'remitente' => ['nombre' => $p->tienda ?? 'Tienda en EE. UU.', 'telefono' => '', 'direccion' => $warehouse->address],
            'destinatario' => array_filter(['nombre' => $c->cliente?->nombre, 'telefono' => $c->cliente?->celular, 'documento' => $c->cliente?->nro_documento ?? $c->cliente?->nit,
                'direccion' => "Retira en {$destino->name}"], fn ($v) => $v !== null),
            'sucursal_origen_id' => $warehouse->id, 'sucursal_destino_id' => $destino->id, 'sucursal_retiro_id' => $destino->id,
            'ciudad_origen_id' => $warehouse->ciudad_id ?? Ciudad::where('codigo', 'MIA')->value('id'), 'ciudad_destino_id' => $destino->ciudad_id,
            'descripcion' => mb_substr(trim(($p->tienda ? "{$p->tienda}: " : '').($p->contenido ?? 'Compra en EE. UU.')), 0, 200), 'total_piezas' => 1,
            'peso_real_kg' => $p->peso_kg, 'peso_volumetrico_kg' => $p->peso_volumetrico_kg, 'peso_tarifable_kg' => $p->peso_cobrable_kg,
            'modalidad_pago' => 'COLLECT', 'importe_flete' => $p->importe_bs ?? 0, 'importe_total' => $p->importe_bs ?? 0, 'tarifa_confirmada' => true,
        ]);
        $pieza = Pieza::create(['guia_id' => $g->id, 'nro_pieza' => 1, 'codigo' => $p->codigo, 'estado' => 'MIA', 'peso_kg' => $p->peso_kg,
            'largo_cm' => $p->largo_cm, 'ancho_cm' => $p->ancho_cm, 'alto_cm' => $p->alto_cm, 'descripcion' => $p->contenido ? mb_substr($p->contenido, 0, 200) : null]);
        $g->eventos()->create(['pieza_id' => $pieza->id, 'estado' => 'MIA', 'ocurrido_en' => now(), 'user_id' => $u->id, 'sucursal_id' => $warehouse->id,
            'descripcion' => "Recibido en el warehouse de Miami ({$c->codigo})"]);
        $pre?->update(['estado' => 'RECIBIDA', 'guia_id' => $g->id]);
        $p->update(['casillero_id' => $c->id, 'prealerta_id' => $pre?->id, 'guia_id' => $g->id, 'estado' => 'EN_MIAMI', 'identificado_en' => now()->format('Y-m-d H:i:s')]);

        return $g;
    }

    private function avisar(BoxPaquete $p): void
    {
        if ($p->guia_id && ($g = Guia::find($p->guia_id))) {
            $this->notificador->notificar($g, 'BOX_RECIBIDO', ['detalle' => trim(($p->tienda ? "{$p->tienda} · " : '').self::detalle($p))]);
        }
    }

    private function casilleroPorCodigo(string $codigo): Casillero
    {
        return Casillero::whereRaw('upper(codigo) = upper(?)', [trim($codigo)])->first()
            ?? throw ValidationException::withMessages(['casillero' => "No existe el casillero {$codigo}."]);
    }

    private function tarifa(?int $id, ?Casillero $c): BoxTarifa
    {
        return ($id ? BoxTarifa::find($id) : null) ?? ($c?->tarifa_id ? BoxTarifa::find($c->tarifa_id) : null)
            ?? CotizadorBox::tarifaPorDefecto()
            ?? throw ValidationException::withMessages(['tarifa_id' => 'No hay tarifas: cargá una en Tarifas y cambio.']);
    }
}
