<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "La pieza es la unidad de control" (principio de diseño #1 del documento
 * guía) -- `codigo` (EMP-GUIA-PIEZA/TOTAL, sección 6.1) y `nro_pieza` se
 * autoasignan según las piezas que ya tenga la guía si no se pasan.
 */
class Pieza extends Model
{
    use HasUuids;

    protected $table = 'pieza';

    protected $attributes = [
        'estado' => 'PRE',
        'etiqueta_impresa' => false,
    ];

    protected $fillable = [
        'guia_id', 'nro_pieza', 'codigo', 'tipo_embalaje', 'descripcion',
        'peso_kg', 'largo_cm', 'ancho_cm', 'alto_cm', 'estado',
        'contenedor_id', 'ubicacion_id', 'etiqueta_impresa',
        // Modelo v14: tipo de envío (sobre, caja aérea o terrestre), categoría de contenido y artículo restringido.
        'tipo_envio', 'categoria', 'tipo_carga',
        // Contingencia de etiquetas: PENDIENTE, IMPRESA, PRENUMERADA (sticker del kit), MANUAL o ROTULO.
        'etiqueta_estado', 'etiqueta_codigo',
    ];

    protected function casts(): array
    {
        return [
            'peso_kg' => 'decimal:2',
            'largo_cm' => 'decimal:1',
            'ancho_cm' => 'decimal:1',
            'alto_cm' => 'decimal:1',
            'etiqueta_impresa' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Pieza $pieza) {
            if (! $pieza->nro_pieza) {
                $pieza->nro_pieza = ($pieza->guia?->piezas()->max('nro_pieza') ?? 0) + 1;
            }

            if (! $pieza->codigo) {
                $guia = $pieza->guia;
                $sigla = tenant()?->siglaOperativa() ?? 'EMP';
                $total = max($guia->total_piezas, $pieza->nro_pieza);
                $pieza->codigo = "{$sigla}-".str_pad((string) $guia->numero, 8, '0', STR_PAD_LEFT)."-{$pieza->nro_pieza}/{$total}";
            }
        });
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(Guia::class);
    }

    public function tipoEmbalaje(): BelongsTo
    {
        return $this->belongsTo(TipoEmbalaje::class, 'tipo_embalaje', 'codigo');
    }

    public function estadoTracking(): BelongsTo
    {
        return $this->belongsTo(EstadoTracking::class, 'estado', 'codigo');
    }

    public function eventos(): HasMany
    {
        return $this->hasMany(EventoTracking::class)->oldest('ocurrido_en');
    }

    public function ubicacion(): BelongsTo
    {
        return $this->belongsTo(UbicacionAlmacen::class, 'ubicacion_id');
    }

    public function contenedorActual(): BelongsTo
    {
        return $this->belongsTo(Contenedor::class, 'contenedor_id');
    }

    public function contenedores(): BelongsToMany
    {
        return $this->belongsToMany(Contenedor::class, 'contenedor_pieza')
            ->withPivot(['agregada_en', 'retirada_en']);
    }

    /**
     * La pieza de un código leído: su código del sistema o el del sticker del kit que tiene pegado
     * (MSG-22). `Pieza::leida($codigo)->first()`.
     */
    /** LOG-17: una guía retenida (envío observado) no se consolida, manifiesta, carga ni entrega. */
    public static function exigirNoRetenida(?string $guiaId): void
    {
        $g = $guiaId ? DB::table('guia')->where('id', $guiaId)->whereNotNull('retenida_en')->first(['numero', 'retenida_motivo']) : null;
        if ($g) {
            $mensaje = "La guía {$g->numero} está retenida (envío observado: {$g->retenida_motivo}): libérala en LOG-17 antes de moverla.";
            abort(response()->json(['message' => $mensaje, 'codigo' => 'GUIA_RETENIDA', 'errors' => ['codigo' => [$mensaje]]], 422));
        }
    }

    public function scopeLeida($query, string $codigo)
    {
        $c = trim($codigo);

        return $query->where(fn ($q) => $q->where('codigo', $c)->orWhere('etiqueta_codigo', strtoupper($c)));
    }

    /** LOG-22: con el número escrito a mano no se consolida ni se manifiesta (422 con enlace a la bandeja). */
    public function exigirEtiqueta(): void
    {
        self::exigirNoRetenida($this->guia_id);
        if ($this->etiqueta_estado === 'MANUAL') {
            throw ValidationException::withMessages(['codigo' => "La pieza {$this->codigo} tiene el número escrito a mano: pega su sticker antes de consolidarla (LOG-22 Regularización de etiquetas)."]);
        }
    }
}
