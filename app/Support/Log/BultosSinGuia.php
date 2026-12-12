<?php

namespace App\Support\Log;

use App\Models\Branch;
use App\Models\Excepcion;
use App\Models\Guia;
use App\Models\Pieza;
use App\Models\User;
use App\Support\Calendario\Calendario;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * StageLOG · LOG-21 Bultos sin guía: la regla "sin guía en el sistema, no viaja".
 *
 * Al leer en la recepción (LOG-10 o LOG-19) un bulto sin código del sistema, se registra con la
 * sucursal de origen, foto, lo escrito en el paquete y una descripción: se imprime una etiqueta
 * provisional (SG-000001), el bulto va a la zona de retenidos y queda una excepción BULTO_SIN_GUIA.
 * La sucursal de origen ve sus bultos retenidos y los regulariza registrando la guía (MSG-20 o
 * ADM-20); al vincularla, el bulto se libera (sus piezas quedan en el almacén de la recepción).
 */
class BultosSinGuia
{
    public const ZONA = 'America/La_Paz';

    public function __construct(private AlmacenLog $almacen) {}

    public function registrar(array $d, UploadedFile $foto, User $u): object
    {
        if ((int) $d['sucursal_origen_id'] === (int) $d['sucursal_recepcion_id']) {
            throw ValidationException::withMessages(['sucursal_origen_id' => 'La sucursal de origen tiene que ser otra: el bulto llegó de ahí.']);
        }
        $despachoId = isset($d['despacho']) ? DB::table('despacho')->where('numero', (int) $d['despacho'])->value('id') : null;
        if (isset($d['despacho']) && ! $despachoId) {
            throw ValidationException::withMessages(['despacho' => "No existe el despacho {$d['despacho']}."]);
        }
        $ruta = $foto->store('bultos-sin-guia', 'local');

        $id = DB::transaction(function () use ($d, $ruta, $u, $despachoId) {
            $n = (int) DB::selectOne("select nextval('bulto_sin_guia_seq') as n")->n;
            $codigo = 'SG-'.str_pad((string) $n, 6, '0', STR_PAD_LEFT);
            $id = DB::table('bulto_sin_guia')->insertGetId([
                'codigo_provisional' => $codigo, 'sucursal_origen_id' => $d['sucursal_origen_id'], 'sucursal_recepcion_id' => $d['sucursal_recepcion_id'],
                'despacho_id' => $despachoId, 'descripcion' => $d['descripcion'] ?? null, 'datos_visibles' => $d['datos_visibles'] ?? null,
                'foto_url' => $ruta, 'detectado_por' => $u->id, 'detectado_en' => now()->format('Y-m-d H:i:s'),
            ]);
            $origen = $this->almacen->abreviatura((int) $d['sucursal_origen_id']);
            Excepcion::create(['tipo' => 'BULTO_SIN_GUIA', 'severidad' => 'MEDIA', 'sucursal_id' => $d['sucursal_origen_id'],
                'detalle' => "Bulto {$codigo} llegó de {$origen} sin guía en el sistema; retenido en ".$this->almacen->abreviatura((int) $d['sucursal_recepcion_id']).'.']);

            return $id;
        });

        return $this->obtener($id);
    }

    public function obtener(int $id): object
    {
        return DB::table('bulto_sin_guia')->find($id) ?? abort(response()->json(['message' => 'No existe ese bulto.', 'codigo' => 'NO_EXISTE'], 404));
    }

    /** Bandeja: retenidos (por defecto) con los días retenido; filtro por sucursal de origen o de recepción. */
    public function bandeja(?int $origen, ?int $recepcion, string $estado): Collection
    {
        return DB::table('bulto_sin_guia')->when($origen, fn ($q) => $q->where('sucursal_origen_id', $origen))
            ->when($recepcion, fn ($q) => $q->where('sucursal_recepcion_id', $recepcion))->where('estado', $estado)
            ->orderBy('detectado_en')->limit(300)->get()->map(fn ($b) => $this->json($b));
    }

    /**
     * Regularizar: la sucursal de origen registró la guía (MSG-20 o ADM-20); al vincularla el bulto se
     * libera y sus piezas quedan en el almacén de la sucursal que lo retuvo.
     */
    public function regularizar(object $b, string $guia, User $u): object
    {
        $this->exigirRetenido($b);
        $g = (preg_match('/^[0-9a-f-]{36}$/i', $guia) ? Guia::find($guia) : Guia::where('numero', (int) $guia)->first())
            ?? throw ValidationException::withMessages(['guia' => "No existe la guía {$guia}."]);
        if ($g->sucursal_origen_id !== $b->sucursal_origen_id) {
            throw ValidationException::withMessages(['guia' => "La guía {$g->numero} no es de la sucursal de origen del bulto."]);
        }
        if ($g->estado === 'ANU' || DB::table('bulto_sin_guia')->where('guia_id', $g->id)->exists()) {
            throw ValidationException::withMessages(['guia' => "La guía {$g->numero} está anulada o ya regularizó otro bulto."]);
        }
        DB::transaction(function () use ($b, $g, $u) {
            DB::table('bulto_sin_guia')->where('id', $b->id)->update(['estado' => 'REGISTRADO', 'guia_id' => $g->id,
                'regularizado_por' => $u->id, 'regularizado_en' => now()->format('Y-m-d H:i:s')]);
            foreach (Pieza::with('guia')->where('guia_id', $g->id)->get() as $p) {
                $this->almacen->llegada($p, $b->sucursal_recepcion_id, $u);
            }
            $this->cerrarExcepcion($b);
        });

        return $this->obtener($b->id);
    }

    /** Devuelto a origen (no se regularizó). */
    public function devolver(object $b, string $motivo, User $u): object
    {
        $this->exigirRetenido($b);
        DB::transaction(function () use ($b, $motivo, $u) {
            DB::table('bulto_sin_guia')->where('id', $b->id)->update(['estado' => 'DEVUELTO', 'motivo_devolucion' => $motivo,
                'regularizado_por' => $u->id, 'regularizado_en' => now()->format('Y-m-d H:i:s')]);
            $this->cerrarExcepcion($b);
        });

        return $this->obtener($b->id);
    }

    /** Etiqueta provisional (10 × 10) para pegar en el bulto retenido. */
    public function etiqueta(object $b): Response
    {
        $pdf = Pdf::loadView('pdf.bulto-sin-guia', ['b' => $b, 'origen' => Branch::find($b->sucursal_origen_id), 'recepcion' => Branch::find($b->sucursal_recepcion_id),
            'fecha' => Calendario::local($b->detectado_en)])->setPaper([0, 0, 283.46, 283.46]);

        return response($pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "inline; filename=\"{$b->codigo_provisional}.pdf\""]);
    }

    public function foto(object $b)
    {
        return Storage::disk('local')->exists($b->foto_url) ? Storage::disk('local')->response($b->foto_url)
            : abort(response()->json(['message' => 'No está la foto.', 'codigo' => 'NO_EXISTE'], 404));
    }

    public function json(object $b): array
    {
        // Horas "de reloj" (como las escribió la app): se comparan sin convertir de zona.
        $hasta = $b->regularizado_en ? substr((string) $b->regularizado_en, 0, 19) : now()->format('Y-m-d H:i:s');
        $dias = (int) floor((strtotime($hasta) - strtotime(substr((string) $b->detectado_en, 0, 19))) / 86400);

        return [
            'id' => $b->id, 'codigo' => $b->codigo_provisional, 'estado' => $b->estado,
            'origen' => $this->almacen->abreviatura($b->sucursal_origen_id), 'sucursal_origen_id' => $b->sucursal_origen_id,
            'recibido_en' => $this->almacen->abreviatura($b->sucursal_recepcion_id), 'sucursal_recepcion_id' => $b->sucursal_recepcion_id,
            'despacho' => $b->despacho_id ? (int) DB::table('despacho')->where('id', $b->despacho_id)->value('numero') : null,
            'descripcion' => $b->descripcion, 'datos_visibles' => $b->datos_visibles,
            'detectado_en' => Calendario::local($b->detectado_en), 'dias_retenido' => $dias,
            /** Rojo desde 2 días retenido. */
            'alerta' => $b->estado === 'RETENIDO' && $dias >= 2,
            'guia' => $b->guia_id ? (int) DB::table('guia')->where('id', $b->guia_id)->value('numero') : null,
            'foto_url' => route('tenant.log.bultos-sin-guia.foto', $b->id), 'etiqueta_url' => route('tenant.log.bultos-sin-guia.etiqueta', $b->id),
        ];
    }

    private function cerrarExcepcion(object $b): void
    {
        Excepcion::where('tipo', 'BULTO_SIN_GUIA')->where('estado', '<>', 'CERRADA')->where('detalle', 'like', "Bulto {$b->codigo_provisional} %")
            ->update(['estado' => 'CERRADA', 'cerrada_en' => now()->format('Y-m-d H:i:s'), 'resolucion' => 'ENCONTRADA']);
    }

    private function exigirRetenido(object $b): void
    {
        if ($b->estado !== 'RETENIDO') {
            throw ValidationException::withMessages(['bulto' => "El bulto {$b->codigo_provisional} ya fue ".($b->estado === 'REGISTRADO' ? 'regularizado.' : 'devuelto.')]);
        }
    }
}
