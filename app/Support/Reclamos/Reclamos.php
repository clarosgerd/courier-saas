<?php

namespace App\Support\Reclamos;

use App\Jobs\SendWhatsAppPlantilla;
use App\Models\Cliente;
use App\Models\ClienteUsuario;
use App\Models\CuentaCorrienteMov;
use App\Models\Guia;
use App\Models\Reclamo;
use App\Models\ReclamoDocumento;
use App\Models\User;
use App\Support\Calendario\Calendario;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reclamos de clientes (StageCLI CLI-16) y su gestión en StageADMIN.
 *
 * Ciclo: RECIBIDO → EN_REVISION → APROBADO (con el monto aprobado) o RECHAZADO (con la resolución)
 * → PAGADO. Cada cambio de estado, mensaje y adjunto queda en `reclamo_documento` y arma la línea
 * de tiempo. Si la guía va asegurada, el monto asegurado es el tope (lo que se reclama y lo que se
 * aprueba). Plazo de respuesta: 10 días.
 */
class Reclamos
{
    public const PLAZO_DIAS = 10;

    public const TIPOS = [
        'PERDIDA' => 'Pérdida', 'DANO' => 'Daño', 'DEMORA' => 'Demora', 'FALTANTE' => 'Faltante de piezas', 'COBRO' => 'Cobro incorrecto',
    ];

    public const ESTADOS = [
        'RECIBIDO' => 'Recibido', 'EN_REVISION' => 'En revisión', 'APROBADO' => 'Aprobado', 'RECHAZADO' => 'Rechazado', 'PAGADO' => 'Pagado',
    ];

    /** El cliente presenta un reclamo sobre una de sus guías. */
    public function presentar(Cliente $cliente, ClienteUsuario $autor, Guia $guia, array $d, array $fotos, array $documentos): Reclamo
    {
        if ($guia->estado === 'ANU') {
            throw ValidationException::withMessages(['guia_id' => 'La guía está anulada.']);
        }
        if ($d['tipo'] === 'DANO' && ! $fotos) {
            throw ValidationException::withMessages(['fotos' => 'Para un reclamo por daño, subí al menos una foto.']);
        }
        $tope = $guia->asegurado ? (float) $guia->valor_declarado : null;
        if ($tope !== null && (float) ($d['monto_reclamado'] ?? 0) > $tope) {
            throw ValidationException::withMessages(['monto_reclamado' => 'El envío está asegurado por Bs '.number_format($tope, 2, ',', '.').': es lo máximo que podés reclamar.']);
        }
        if (Reclamo::where('guia_id', $guia->id)->where('tipo', $d['tipo'])->whereIn('estado', ['RECIBIDO', 'EN_REVISION'])->exists()) {
            throw ValidationException::withMessages(['tipo' => 'Ya tenés un reclamo de ese tipo en curso para esta guía.']);
        }

        return DB::transaction(function () use ($cliente, $autor, $guia, $d, $fotos, $documentos, $tope) {
            // Numeración correlativa: se bloquea la tabla hasta el commit (como al abrirlo desde una excepción).
            DB::statement('LOCK TABLE reclamo IN SHARE ROW EXCLUSIVE MODE');
            $reclamo = Reclamo::create([
                'numero' => (int) (DB::table('reclamo')->max('numero') ?? 0) + 1,
                'guia_id' => $guia->id, 'cliente_id' => $cliente->id, 'cliente_usuario_id' => $autor->id,
                'tipo' => $d['tipo'], 'descripcion' => $d['descripcion'], 'monto_reclamado' => $d['monto_reclamado'] ?? 0,
                'tope_asegurado' => $tope, 'plazo_respuesta' => Calendario::dia()->addDays(self::PLAZO_DIAS)->toDateString(),
                'datos_pago' => $d['datos_bancarios'] ?? null, 'created_by' => $autor->user_id,
            ]);
            $this->anotar($reclamo, 'ESTADO', 'CLIENTE', null, 'Recibido');
            foreach ($fotos as $f) {
                $this->adjuntar($reclamo, $f, 'FOTO', 'CLIENTE');
            }
            foreach ($documentos as $f) {
                $this->adjuntar($reclamo, $f, 'DOCUMENTO', 'CLIENTE');
            }

            return $reclamo;
        });
    }

    /** Un mensaje (y adjuntos) de una de las partes. */
    public function mensaje(Reclamo $reclamo, string $autor, ?User $user, ?string $texto, array $adjuntos = []): void
    {
        DB::transaction(function () use ($reclamo, $autor, $user, $texto, $adjuntos) {
            if ($texto) {
                $this->anotar($reclamo, 'MENSAJE', $autor, $user, $texto);
            }
            foreach ($adjuntos as $f) {
                $this->adjuntar($reclamo, $f, str_starts_with((string) $f->getMimeType(), 'image/') ? 'FOTO' : 'DOCUMENTO', $autor, $user);
            }
        });
        if ($autor === 'EMPRESA') {
            $this->avisar($reclamo, 'Nuevo mensaje de la empresa');
        }
    }

    /** La empresa cambia el estado (con lo que corresponda a cada uno). */
    public function cambiarEstado(Reclamo $reclamo, string $estado, User $user, array $d = []): Reclamo
    {
        $desde = ['EN_REVISION' => ['RECIBIDO'], 'APROBADO' => ['RECIBIDO', 'EN_REVISION'], 'RECHAZADO' => ['RECIBIDO', 'EN_REVISION'], 'PAGADO' => ['APROBADO']][$estado];
        if (! in_array($reclamo->estado, $desde, true)) {
            throw ValidationException::withMessages(['estado' => 'El reclamo está '.mb_strtolower(self::ESTADOS[$reclamo->estado]).': no puede pasar a '.mb_strtolower(self::ESTADOS[$estado]).'.']);
        }
        if ($estado === 'APROBADO') {
            $monto = (float) $d['monto_aprobado'];
            if ($reclamo->tope_asegurado !== null && $monto > (float) $reclamo->tope_asegurado) {
                throw ValidationException::withMessages(['monto_aprobado' => 'No puede superar el monto asegurado (Bs '.number_format((float) $reclamo->tope_asegurado, 2, ',', '.').').']);
            }
        }

        // Pagado a la cuenta corriente (cliente con crédito): un abono en vez de una transferencia.
        $aCuenta = $estado === 'PAGADO' && ! empty($d['a_cuenta_corriente']);
        if ($aCuenta && $reclamo->cliente?->modalidad_pago !== 'CREDITO') {
            throw ValidationException::withMessages(['a_cuenta_corriente' => 'El cliente no tiene cuenta corriente (no es de crédito).']);
        }
        if ($aCuenta) {
            $d['referencia'] = 'CUENTA_CORRIENTE';
        }

        DB::transaction(function () use ($reclamo, $estado, $user, $d, $aCuenta) {
            if ($aCuenta) {
                CuentaCorrienteMov::create([
                    'cliente_id' => $reclamo->cliente_id, 'tipo' => 'ABONO', 'guia_id' => $reclamo->guia_id, 'importe' => -abs((float) $reclamo->monto_aprobado),
                    'descripcion' => "Reclamo Nº {$reclamo->numero} (guía ".($reclamo->guia?->numero ?? '').') abonado a la cuenta', 'fecha' => now(),
                ]);
            }
            $reclamo->update(array_filter([
                'estado' => $estado,
                'monto_aprobado' => $estado === 'APROBADO' ? $d['monto_aprobado'] : null,
                'resolucion' => $d['resolucion'] ?? null,
                'resuelto_por' => in_array($estado, ['APROBADO', 'RECHAZADO'], true) ? $user->id : null,
                'resuelto_en' => in_array($estado, ['APROBADO', 'RECHAZADO'], true) ? now()->format('Y-m-d H:i:s') : null,
                'pagado_en' => $estado === 'PAGADO' ? now()->format('Y-m-d H:i:s') : null,
                'datos_pago' => $estado === 'PAGADO' && ! empty($d['referencia']) ? [...($reclamo->datos_pago ?? []), 'referencia_pago' => $d['referencia']] : null,
            ], fn ($v) => $v !== null));
            $texto = self::ESTADOS[$estado].match ($estado) {
                'APROBADO' => ': Bs '.number_format((float) $d['monto_aprobado'], 2, ',', '.'),
                'PAGADO' => $aCuenta ? ': abonado a la cuenta corriente' : (! empty($d['referencia']) ? " (ref. {$d['referencia']})" : ''),
                default => '',
            }.(! empty($d['resolucion']) ? " — {$d['resolucion']}" : '');
            $this->anotar($reclamo, 'ESTADO', 'EMPRESA', $user, $texto);
        });
        $this->avisar($reclamo, self::ESTADOS[$estado]);

        return $reclamo->fresh();
    }

    public function json(Reclamo $r, bool $conDetalle = false): array
    {
        $r->loadMissing(['guia:id,numero,asegurado', 'cliente:id,codigo,nombre']);

        return [
            'id' => $r->id,
            'numero' => $r->numero,
            'guia' => $r->guia ? ['id' => $r->guia->id, 'numero' => $r->guia->numero] : null,
            'tipo' => ['codigo' => $r->tipo, 'nombre' => self::TIPOS[$r->tipo] ?? $r->tipo],
            'estado' => ['codigo' => $r->estado, 'nombre' => self::ESTADOS[$r->estado] ?? $r->estado],
            'monto_reclamado' => (float) $r->monto_reclamado,
            'monto_aprobado' => $r->monto_aprobado !== null ? (float) $r->monto_aprobado : null,
            /** Si la guía iba asegurada: lo máximo que se puede reclamar y aprobar. */
            'tope_asegurado' => $r->tope_asegurado !== null ? (float) $r->tope_asegurado : null,
            'plazo_respuesta' => $r->plazo_respuesta?->toDateString(),
            'plazo_vencido' => in_array($r->estado, ['RECIBIDO', 'EN_REVISION'], true) && $r->plazo_respuesta?->lt(Calendario::dia()),
            'creado_en' => Calendario::localONull($r->getRawOriginal('created_at')),
            ...($conDetalle ? [
                'cliente' => $r->cliente ? ['id' => $r->cliente->id, 'codigo' => $r->cliente->codigo, 'nombre' => $r->cliente->nombre] : null,
                'descripcion' => $r->descripcion,
                'resolucion' => $r->resolucion,
                'datos_bancarios' => $r->datos_pago,
                'pagado_en' => Calendario::localONull($r->getRawOriginal('pagado_en')),
                /** Línea de tiempo: cambios de estado, mensajes y adjuntos de las dos partes. */
                'timeline' => $r->documentos()->orderBy('created_at')->orderBy('id')->get()->map(fn (ReclamoDocumento $doc) => [
                    'id' => $doc->id, 'tipo' => $doc->tipo, 'autor' => $doc->autor_tipo,
                    'texto' => $doc->texto, 'archivo' => $doc->url ? ['nombre' => $doc->nombre, 'mime' => $doc->mime] : null,
                    'fecha' => Calendario::local($doc->getRawOriginal('created_at')),
                ])->values(),
            ] : []),
        ];
    }

    private function anotar(Reclamo $r, string $tipo, string $autor, ?User $user, string $texto): void
    {
        ReclamoDocumento::create(['reclamo_id' => $r->id, 'tipo' => $tipo, 'texto' => $texto, 'autor_tipo' => $autor, 'user_id' => $user?->id]);
    }

    private function adjuntar(Reclamo $r, UploadedFile $f, string $tipo, string $autor, ?User $user = null): void
    {
        ReclamoDocumento::create([
            'reclamo_id' => $r->id, 'tipo' => $tipo, 'url' => $f->store("reclamos/{$r->id}", 'local'),
            'nombre' => mb_substr($f->getClientOriginalName(), 0, 200), 'mime' => $f->getMimeType(), 'autor_tipo' => $autor, 'user_id' => $user?->id,
        ]);
    }

    /** WhatsApp al cliente: "Tu reclamo Nº 12 de la guía 345: Aprobado". */
    private function avisar(Reclamo $r, string $novedad): void
    {
        $r->loadMissing('guia:id,numero', 'cliente');
        $celular = ($r->cliente_usuario_id ? ClienteUsuario::whereKey($r->cliente_usuario_id)->value('celular') : null) ?: $r->cliente?->celular;
        if ($celular) {
            SendWhatsAppPlantilla::dispatch($celular, 'plantilla_reclamo_actualizado', [(string) $r->numero, (string) $r->guia?->numero, $novedad]);
        }
    }
}
