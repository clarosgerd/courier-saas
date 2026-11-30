<?php

namespace App\Support\Box;

use App\Models\BoxEmbarque;
use App\Models\BoxPaquete;
use App\Models\Branch;
use App\Models\Guia;
use App\Models\Pieza;
use App\Models\User;
use App\Support\Log\AlmacenLog;
use App\Support\Notificaciones\NotificadorGuia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageBOX · Embarques internacionales.
 *
 * Se arma en el warehouse (modalidad, agencia despachante, destino en Bolivia) leyendo los
 * stickers de los paquetes identificados que están en Miami. Documentos: guía del transporte (guía
 * aérea, BL o ticket), facturas de compra (las de las prealertas: "42 de 42"), DUI y el manifiesto
 * (PDF generado). Avanza Abierto → Salió de Miami (exige la guía del transporte) → En aduana →
 * Liberado (exige el DUI) → Recibido en Bolivia. Cada paso registra el evento de tracking en todos
 * los paquetes (DES, HUB, HUB, ARR) y avisa al cliente (BOX_EMBARQUE con el detalle).
 */
class Embarques
{
    public const PASOS = [
        'ABIERTO' => ['siguiente' => 'SALIO', 'nombre' => 'Abierto'],
        'SALIO' => ['siguiente' => 'EN_ADUANA', 'nombre' => 'Salió de Miami', 'columna' => 'salio_en', 'evento' => 'DES', 'paquete' => 'EMBARCADO'],
        'EN_ADUANA' => ['siguiente' => 'LIBERADO', 'nombre' => 'En aduana', 'columna' => 'aduana_en', 'evento' => 'HUB', 'paquete' => 'EN_ADUANA'],
        'LIBERADO' => ['siguiente' => 'RECIBIDO', 'nombre' => 'Liberado', 'columna' => 'liberado_en', 'evento' => 'HUB', 'paquete' => 'LIBERADO'],
        'RECIBIDO' => ['siguiente' => null, 'nombre' => 'Recibido', 'columna' => 'recibido_en', 'evento' => 'ARR', 'paquete' => 'EN_BOLIVIA'],
    ];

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
                'sucursal_origen_id' => $warehouse->id, 'sucursal_destino_id' => $destino->id, 'modalidad' => $d['modalidad'],
                'agencia_despachante' => $d['agencia_despachante'] ?? null, 'guia_transporte' => $d['guia_transporte'] ?? null, 'created_by' => $u->id]);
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

    public function documento(BoxEmbarque $e, string $tipo, UploadedFile $archivo, ?string $nombre, User $u): void
    {
        DB::table('box_embarque_documento')->insert(['embarque_id' => $e->id, 'tipo' => $tipo, 'nombre' => mb_substr($nombre ?? $archivo->getClientOriginalName(), 0, 150),
            'archivo' => $archivo->store("box/embarques/{$e->id}", 'local'), 'subido_por' => $u->id, 'created_at' => now()->format('Y-m-d H:i:s')]);
    }

    /** Pasar al siguiente estado: evento en cada paquete y aviso al cliente. */
    public function avanzar(BoxEmbarque $e, User $u): BoxEmbarque
    {
        $siguiente = self::PASOS[$e->estado]['siguiente'] ?? throw ValidationException::withMessages(['estado' => 'El embarque ya se recibió.']);
        $paso = self::PASOS[$siguiente];
        $paquetes = BoxPaquete::where('embarque_id', $e->id)->get();
        if ($siguiente === 'SALIO') {
            if ($paquetes->isEmpty()) {
                throw ValidationException::withMessages(['estado' => 'El embarque está vacío: leé los stickers de los paquetes.']);
            }
            if (! $e->guia_transporte && ! $this->tieneDocumento($e, 'GUIA_TRANSPORTE')) {
                throw ValidationException::withMessages(['estado' => 'Falta la guía del transporte (número o documento) para que salga de Miami.']);
            }
        }
        if ($siguiente === 'LIBERADO' && ! $this->tieneDocumento($e, 'DUI')) {
            throw ValidationException::withMessages(['estado' => 'Falta el DUI de importación para liberarlo.']);
        }
        $sucursal = in_array($siguiente, ['SALIO'], true) ? $e->sucursal_origen_id : $e->sucursal_destino_id;
        $detalle = match ($siguiente) {
            'SALIO' => 'Salió de Miami hacia Bolivia', 'EN_ADUANA' => 'Llegó a Bolivia y está en aduana', 'LIBERADO' => 'Liberado de aduana',
            default => 'Recibido en '.Branch::whereKey($e->sucursal_destino_id)->value('name'),
        };
        DB::transaction(function () use ($e, $siguiente, $paso, $paquetes, $sucursal, $detalle, $u) {
            foreach (Pieza::with('guia')->whereIn('guia_id', $paquetes->pluck('guia_id'))->get() as $pieza) {
                $this->almacen->evento($pieza, $paso['evento'], $sucursal, $u, "{$detalle} (embarque {$e->codigo})");
            }
            BoxPaquete::where('embarque_id', $e->id)->update(['estado' => $paso['paquete']]);
            $e->update(['estado' => $siguiente, $paso['columna'] => now()->format('Y-m-d H:i:s')]);
        });
        foreach (Guia::whereIn('id', $paquetes->pluck('guia_id'))->get() as $g) {
            $this->notificador->notificar($g, 'BOX_EMBARQUE', ['detalle' => $detalle]);
        }

        return $e->refresh();
    }

    public function json(BoxEmbarque $e, bool $detalle = false): array
    {
        $paquetes = BoxPaquete::with('casillero.cliente:id,nombre')->where('embarque_id', $e->id)->orderBy('codigo')->get();
        $conFactura = $paquetes->filter(fn ($p) => $p->prealerta_id && DB::table('prealerta')->where('id', $p->prealerta_id)->whereNotNull('factura_url')->exists())->count();
        $docs = DB::table('box_embarque_documento')->where('embarque_id', $e->id)->orderBy('id')->get();
        $iso = fn ($c) => $e->getRawOriginal($c) ? str_replace(' ', 'T', substr((string) $e->getRawOriginal($c), 0, 19)).'Z' : null;
        $documentos = [
            ['tipo' => 'GUIA_TRANSPORTE', 'nombre' => 'Guía aérea / documento', 'estado' => $e->guia_transporte || $docs->contains('tipo', 'GUIA_TRANSPORTE') ? 'CARGADO' : 'PENDIENTE',
                'detalle' => $e->guia_transporte],
            ['tipo' => 'FACTURAS', 'nombre' => 'Facturas de compra', 'estado' => $paquetes->isNotEmpty() && $conFactura === $paquetes->count() ? 'COMPLETO' : 'PENDIENTE',
                'detalle' => "{$conFactura} de {$paquetes->count()}"],
            ['tipo' => 'DUI', 'nombre' => 'DUI de importación', 'estado' => $docs->contains('tipo', 'DUI') ? 'CARGADO' : 'PENDIENTE', 'detalle' => null],
            ['tipo' => 'MANIFIESTO', 'nombre' => 'Manifiesto', 'estado' => $paquetes->isNotEmpty() ? 'GENERADO' : 'PENDIENTE', 'detalle' => null],
        ];

        return [
            'id' => $e->id, 'codigo' => $e->codigo, 'modalidad' => $e->modalidad, 'agencia_despachante' => $e->agencia_despachante, 'guia_transporte' => $e->guia_transporte,
            'estado' => $e->estado, 'estado_nombre' => self::PASOS[$e->estado]['nombre'],
            'origen' => Branch::whereKey($e->sucursal_origen_id)->value('name'), 'destino' => Branch::whereKey($e->sucursal_destino_id)->value('name'),
            'paquetes' => $paquetes->count(), 'peso_kg' => round((float) $paquetes->sum('peso_kg'), 2),
            'documentos_pendientes' => collect($documentos)->where('estado', 'PENDIENTE')->count(),
            ...($detalle ? [
                /** El recorrido para la línea de tiempo. */
                'recorrido' => collect(self::PASOS)->map(fn ($p, $estado) => ['estado' => $estado, 'nombre' => $p['nombre'],
                    'en' => isset($p['columna']) ? $iso($p['columna']) : $iso('created_at')])->values(),
                'siguiente' => self::PASOS[$e->estado]['siguiente'],
                'documentos' => $documentos,
                'archivos' => $docs->map(fn ($x) => ['id' => $x->id, 'tipo' => $x->tipo, 'nombre' => $x->nombre])->values(),
                'detalle_paquetes' => $paquetes->map(fn (BoxPaquete $p) => ['id' => $p->id, 'codigo' => $p->codigo, 'casillero' => $p->casillero?->codigo,
                    'cliente' => $p->casillero?->cliente?->nombre, 'contenido' => $p->contenido, 'valor_usd' => $p->valor_usd !== null ? (float) $p->valor_usd : null,
                    'peso_kg' => (float) $p->peso_kg, 'estado' => $p->estado])->values(),
            ] : []),
        ];
    }

    private function tieneDocumento(BoxEmbarque $e, string $tipo): bool
    {
        return DB::table('box_embarque_documento')->where('embarque_id', $e->id)->where('tipo', $tipo)->exists();
    }

    private function exigirAbierto(BoxEmbarque $e): void
    {
        if ($e->estado !== 'ABIERTO') {
            throw ValidationException::withMessages(['embarque' => "El embarque {$e->codigo} ya salió: no se cambian sus paquetes."]);
        }
    }
}
