<?php

namespace App\Support\Box;

use App\Models\BoxEmbarque;
use App\Models\BoxPaquete;
use App\Models\Branch;
use App\Models\Guia;
use App\Models\Pieza;
use App\Models\User;
use App\Support\Air\VuelosAereos;
use App\Support\Log\AlmacenLog;
use App\Support\Notificaciones\NotificadorGuia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageBOX · BOX-03 Embarques internacionales.
 *
 * Se arma en el warehouse (modalidad carga aérea, marítimo o equipaje; documento de transporte,
 * transportista, despachante, destino en Bolivia) leyendo los stickers de los paquetes
 * identificados que están en Miami; avisa si un paquete es de una categoría que la modalidad no
 * admite (p. ej. peligrosos por aire). Documentos de aduana: guía aérea o BL, DUI, manifiesto y las
 * facturas de compra de cada paquete (se completan solas desde las prealertas). Avanza Abierto →
 * Cerrado (no entran más paquetes) → En tránsito (exige el documento de transporte) → En aduana →
 * Liberado (exige el DUI) → Recibido; cada paso registra el evento de tracking en todos los
 * paquetes (EMB, ADU, LIB, ARR) y avisa al cliente (BOX_EMBARQUE). Se anula mientras no salió.
 */
class Embarques
{
    public const PASOS = [
        'ABIERTO' => ['siguiente' => 'CERRADO', 'nombre' => 'Abierto'],
        'CERRADO' => ['siguiente' => 'EN_TRANSITO', 'nombre' => 'Cerrado', 'columna' => 'cerrado_en'],
        'EN_TRANSITO' => ['siguiente' => 'EN_ADUANA', 'nombre' => 'Salió de Miami', 'columna' => 'salida_en', 'evento' => 'EMB', 'paquete' => 'EMBARCADO'],
        'EN_ADUANA' => ['siguiente' => 'LIBERADO', 'nombre' => 'Llegó a aduana', 'columna' => 'aduana_en', 'evento' => 'ADU', 'paquete' => 'EN_ADUANA'],
        'LIBERADO' => ['siguiente' => 'RECIBIDO', 'nombre' => 'Liberado', 'columna' => 'liberado_en', 'evento' => 'LIB', 'paquete' => 'LIBERADO'],
        'RECIBIDO' => ['siguiente' => null, 'nombre' => 'Recibido', 'columna' => 'recibido_en', 'evento' => 'ARR', 'paquete' => 'EN_BOLIVIA'],
    ];

    public const MODALIDADES = ['AEREO_CARGA' => 'Carga aérea', 'MARITIMO' => 'Marítimo', 'EQUIPAJE' => 'Equipaje'];

    public function __construct(private AlmacenLog $almacen, private NotificadorGuia $notificador) {}

    public function crear(Branch $warehouse, array $d, User $u): BoxEmbarque
    {
        if ($warehouse->tipo !== 'WAREHOUSE') {
            throw ValidationException::withMessages(['sucursal_id' => "{$warehouse->name} no es un warehouse."]);
        }
        $destino = Branch::findOrFail($d['destino_id']);
        if ($destino->tipo === 'WAREHOUSE') {
            throw ValidationException::withMessages(['destino_id' => 'El destino es una sucursal en Bolivia.']);
        }

        return DB::transaction(function () use ($warehouse, $destino, $d, $u) {
            DB::statement('LOCK TABLE box_embarque IN SHARE ROW EXCLUSIVE MODE');
            $n = BoxEmbarque::count() + 1;

            return BoxEmbarque::create(['codigo' => (tenant()?->siglaOperativa() ?? 'BOX').'-EMB-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
                'sucursal_origen_id' => $warehouse->id, 'sucursal_destino_id' => $destino->id, 'created_by' => $u->id]
                + collect($d)->only(['modalidad', 'agencia_despachante', 'documento_transporte', 'transportista', 'costo_flete_usd'])->all()
                + ['llegada_estimada' => isset($d['llegada_estimada']) ? VuelosAereos::aUtc($d['llegada_estimada']) : null]);
        });
    }

    /** Leer el sticker de un paquete para sumarlo al embarque. */
    public function agregar(BoxEmbarque $e, string $codigo): BoxPaquete
    {
        $this->exigirAbierto($e);
        $p = BoxPaquete::whereRaw('upper(codigo) = upper(?)', [trim($codigo)])->first()
            ?? throw ValidationException::withMessages(['codigo' => 'Código desconocido.']);
        if ($p->embarque_id === $e->id) {
            throw ValidationException::withMessages(['codigo' => "{$p->codigo} ya está en este embarque."]);
        }
        if ($p->embarque_id) {
            throw ValidationException::withMessages(['codigo' => "{$p->codigo} ya está en el embarque ".BoxEmbarque::whereKey($p->embarque_id)->value('codigo').'.']);
        }
        if ($p->estado !== 'EN_MIAMI' || ! $p->guia_id) {
            throw ValidationException::withMessages(['codigo' => $p->estado === 'SIN_IDENTIFICAR' ? "{$p->codigo} está sin identificar: asignalo a un casillero antes."
                : "{$p->codigo} no está en el warehouse ({$p->estado})."]);
        }
        if ($p->sucursal_id !== $e->sucursal_origen_id) {
            throw ValidationException::withMessages(['codigo' => "{$p->codigo} está en otro warehouse."]);
        }
        $p->update(['embarque_id' => $e->id]);

        return $p;
    }

    public function quitar(BoxEmbarque $e, BoxPaquete $p): void
    {
        $this->exigirAbierto($e);
        if ($p->embarque_id !== $e->id) {
            throw ValidationException::withMessages(['paquete' => "{$p->codigo} no está en este embarque."]);
        }
        $p->update(['embarque_id' => null]);
    }

    /** Documento del embarque (guía aérea, BL, DUI, manifiesto, permiso, otro). */
    public function documento(BoxEmbarque $e, array $d, UploadedFile $archivo, User $u): void
    {
        $this->guardarDocumento(['embarque_id' => $e->id], $d, $archivo, "box/embarques/{$e->id}", $u);
        if ($d['tipo'] === 'DUI' && ! empty($d['numero']) && ! $e->dui_numero) {
            $e->update(['dui_numero' => $d['numero']]);
        }
    }

    /** Documento de un paquete (factura de compra o permiso), si no vino con la prealerta. */
    public function documentoPaquete(BoxPaquete $p, array $d, UploadedFile $archivo, User $u): void
    {
        $this->guardarDocumento(['paquete_id' => $p->id], $d, $archivo, "box/paquetes/{$p->id}", $u);
    }

    /** Pasar al siguiente estado: evento en cada paquete y aviso al cliente. */
    public function avanzar(BoxEmbarque $e, User $u): BoxEmbarque
    {
        $siguiente = self::PASOS[$e->estado]['siguiente'] ?? throw ValidationException::withMessages(['estado' => $e->estado === 'ANULADO' ? 'El embarque está anulado.' : 'El embarque ya se recibió.']);
        $paso = self::PASOS[$siguiente];
        $paquetes = BoxPaquete::where('embarque_id', $e->id)->get();
        if ($siguiente === 'CERRADO' && $paquetes->isEmpty()) {
            throw ValidationException::withMessages(['estado' => 'El embarque está vacío: leé los stickers de los paquetes.']);
        }
        if ($siguiente === 'EN_TRANSITO' && ! $e->documento_transporte && ! $this->tieneDocumento($e, ['GUIA_AEREA', 'BL'])) {
            throw ValidationException::withMessages(['estado' => 'Falta el documento de transporte (guía aérea, BL o vuelo y pasajero) para que salga de Miami.']);
        }
        if ($siguiente === 'LIBERADO' && ! $e->dui_numero && ! $this->tieneDocumento($e, ['DUI'])) {
            throw ValidationException::withMessages(['estado' => 'Falta la DUI de importación para liberarlo.']);
        }
        $detalle = match ($siguiente) {
            'CERRADO' => null, 'EN_TRANSITO' => 'Salió de Miami hacia Bolivia', 'EN_ADUANA' => 'Llegó a Bolivia y está en aduana', 'LIBERADO' => 'Liberado de aduana',
            default => 'Recibido en '.Branch::whereKey($e->sucursal_destino_id)->value('name'),
        };
        $sucursal = $siguiente === 'EN_TRANSITO' ? $e->sucursal_origen_id : $e->sucursal_destino_id;
        DB::transaction(function () use ($e, $siguiente, $paso, $paquetes, $sucursal, $detalle, $u) {
            if (isset($paso['evento'])) {
                foreach (Pieza::with('guia')->whereIn('guia_id', $paquetes->pluck('guia_id'))->get() as $pieza) {
                    $this->almacen->evento($pieza, $paso['evento'], $sucursal, $u, "{$detalle} (embarque {$e->codigo})");
                }
                BoxPaquete::where('embarque_id', $e->id)->update(['estado' => $paso['paquete']]);
            }
            $e->update(['estado' => $siguiente, $paso['columna'] => now()->format('Y-m-d H:i:s')]);
        });
        if ($detalle) {
            foreach (Guia::whereIn('id', $paquetes->pluck('guia_id'))->get() as $g) {
                $this->notificador->notificar($g, 'BOX_EMBARQUE', ['detalle' => $detalle]);
            }
        }

        return $e->refresh();
    }

    /** Anular un embarque que todavía no salió: sus paquetes vuelven a quedar libres en el warehouse. */
    public function anular(BoxEmbarque $e): BoxEmbarque
    {
        if (! in_array($e->estado, ['ABIERTO', 'CERRADO'], true)) {
            throw ValidationException::withMessages(['estado' => "El embarque está {$e->estado}: ya no se anula."]);
        }
        DB::transaction(function () use ($e) {
            BoxPaquete::where('embarque_id', $e->id)->update(['embarque_id' => null]);
            $e->update(['estado' => 'ANULADO', 'anulado_en' => now()->format('Y-m-d H:i:s')]);
        });

        return $e->refresh();
    }

    public function json(BoxEmbarque $e, bool $detalle = false): array
    {
        $paquetes = BoxPaquete::with('casillero.cliente:id,nombre')->where('embarque_id', $e->id)->orderBy('codigo')->get();
        $conFactura = $paquetes->filter(fn ($p) => ($p->prealerta_id && DB::table('prealerta')->where('id', $p->prealerta_id)->whereNotNull('factura_url')->exists())
            || DB::table('documento_aduana')->where('paquete_id', $p->id)->where('tipo', 'FACTURA_COMPRA')->exists())->count();
        $docs = DB::table('documento_aduana')->where('embarque_id', $e->id)->orderBy('id')->get();
        $iso = fn ($c) => $e->getRawOriginal($c) ? str_replace(' ', 'T', substr((string) $e->getRawOriginal($c), 0, 19)).'Z' : null;
        $documentos = [
            ['tipo' => 'TRANSPORTE', 'nombre' => 'Guía aérea / BL', 'estado' => $e->documento_transporte || $docs->whereIn('tipo', ['GUIA_AEREA', 'BL'])->isNotEmpty() ? 'CARGADO' : 'PENDIENTE',
                'detalle' => $e->documento_transporte],
            ['tipo' => 'FACTURA_COMPRA', 'nombre' => 'Facturas de compra', 'estado' => $paquetes->isNotEmpty() && $conFactura === $paquetes->count() ? 'COMPLETO' : 'PENDIENTE',
                'detalle' => "{$conFactura} de {$paquetes->count()}"],
            ['tipo' => 'DUI', 'nombre' => 'DUI de importación', 'estado' => $e->dui_numero || $docs->contains('tipo', 'DUI') ? 'CARGADO' : 'PENDIENTE', 'detalle' => $e->dui_numero],
            ['tipo' => 'MANIFIESTO', 'nombre' => 'Manifiesto', 'estado' => $paquetes->isNotEmpty() ? 'GENERADO' : 'PENDIENTE', 'detalle' => null],
        ];
        // Categorías que la modalidad no admite (por aire: peligrosos, pesados, animales vivos).
        $aereo = in_array($e->modalidad, ['AEREO_CARGA', 'EQUIPAJE'], true);
        $noAdmite = DB::table('categoria_contenido')->where($aereo ? 'admite_aereo' : 'admite_terrestre', false)->pluck('descripcion', 'codigo');
        $avisos = $paquetes->filter(fn ($p) => isset($noAdmite[$p->categoria]))
            ->map(fn ($p) => "{$p->codigo}: {$noAdmite[$p->categoria]} no va en ".mb_strtolower(self::MODALIDADES[$e->modalidad]).'.')->values();

        return [
            'id' => $e->id, 'codigo' => $e->codigo, 'modalidad' => $e->modalidad, 'modalidad_nombre' => self::MODALIDADES[$e->modalidad],
            'documento_transporte' => $e->documento_transporte, 'transportista' => $e->transportista, 'agencia_despachante' => $e->agencia_despachante,
            'dui_numero' => $e->dui_numero, 'costo_flete_usd' => $e->costo_flete_usd !== null ? (float) $e->costo_flete_usd : null,
            'estado' => $e->estado, 'estado_nombre' => $e->estado === 'ANULADO' ? 'Anulado' : self::PASOS[$e->estado]['nombre'],
            'origen' => Branch::whereKey($e->sucursal_origen_id)->value('name'), 'destino' => Branch::whereKey($e->sucursal_destino_id)->value('name'),
            'paquetes' => $paquetes->count(), 'peso_kg' => round((float) $paquetes->sum('peso_kg'), 2), 'valor_usd' => round((float) $paquetes->sum('valor_usd'), 2),
            'salida_en' => $iso('salida_en'), 'llegada_estimada' => $iso('llegada_estimada'), 'recibido_en' => $iso('recibido_en'),
            'documentos_pendientes' => collect($documentos)->where('estado', 'PENDIENTE')->count(),
            /** Paquetes de categorías que la modalidad no admite (aviso, no bloquea). */
            'avisos' => $avisos,
            ...($detalle ? [
                /** La línea de tiempo. */
                'recorrido' => collect(self::PASOS)->map(fn ($p, $estado) => ['estado' => $estado, 'nombre' => $p['nombre'],
                    'en' => isset($p['columna']) ? $iso($p['columna']) : $iso('created_at')])->values(),
                'siguiente' => self::PASOS[$e->estado]['siguiente'] ?? null,
                'documentos' => $documentos,
                'archivos' => $docs->map(fn ($x) => ['id' => $x->id, 'tipo' => $x->tipo, 'nombre' => $x->nombre, 'numero' => $x->numero])->values(),
                'detalle_paquetes' => $paquetes->map(fn (BoxPaquete $p) => ['id' => $p->id, 'codigo' => $p->codigo, 'casillero' => $p->casillero?->codigo,
                    'cliente' => $p->casillero?->cliente?->nombre, 'contenido' => $p->contenido, 'categoria' => $p->categoria,
                    'valor_usd' => $p->valor_usd !== null ? (float) $p->valor_usd : null, 'peso_kg' => (float) $p->peso_kg, 'estado' => $p->estado])->values(),
            ] : []),
        ];
    }

    private function guardarDocumento(array $de, array $d, UploadedFile $archivo, string $dir, User $u): void
    {
        DB::table('documento_aduana')->insert($de + ['tipo' => $d['tipo'], 'numero' => $d['numero'] ?? null,
            'nombre' => mb_substr($d['nombre'] ?? $archivo->getClientOriginalName(), 0, 150), 'archivo' => $archivo->store($dir, 'local'),
            'subido_por' => $u->id, 'created_at' => now()->format('Y-m-d H:i:s')]);
    }

    private function tieneDocumento(BoxEmbarque $e, array $tipos): bool
    {
        return DB::table('documento_aduana')->where('embarque_id', $e->id)->whereIn('tipo', $tipos)->exists();
    }

    private function exigirAbierto(BoxEmbarque $e): void
    {
        if ($e->estado !== 'ABIERTO') {
            throw ValidationException::withMessages(['embarque' => "El embarque {$e->codigo} está ".mb_strtolower(self::PASOS[$e->estado]['nombre'] ?? $e->estado).': no se cambian sus paquetes.']);
        }
    }
}
