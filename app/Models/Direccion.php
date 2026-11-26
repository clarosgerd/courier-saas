<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

/**
 * `punto` es `geography(Point,4326)` (PostGIS) y Laravel no trae un cast
 * nativo para leer/escribir eso como objeto -- igual que `shipments.origin_point`
 * en este proyecto, se maneja como WKT. El mutator de abajo acepta
 * [lng, lat] para que crear una dirección en código/tests no tenga que
 * escribir SQL a mano.
 */
class Direccion extends Model
{
    use SoftDeletes;

    protected $table = 'direccion';

    protected $fillable = [
        'cliente_id', 'cliente_usuario_id', 'contacto_id', 'alias', 'ciudad_id',
        'calle', 'numero', 'piso_depto', 'zona_barrio', 'referencia', 'punto',
        'zona_reparto_id', 'audio_url', 'foto_url', 'celular', 'email',
        'predeterminada', 'sirve_recojo', 'contacto_sitio', 'celular_sitio', 'horario_recepcion',
    ];

    protected function casts(): array
    {
        return ['predeterminada' => 'boolean', 'sirve_recojo' => 'boolean', 'horario_recepcion' => 'array'];
    }

    public function setPuntoAttribute(mixed $value): void
    {
        if (is_array($value)) {
            [$lng, $lat] = [(float) $value[0], (float) $value[1]];
            $value = DB::raw("ST_GeogFromText('POINT({$lng} {$lat})')");
        }

        $this->attributes['punto'] = $value;
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function clienteUsuario(): BelongsTo
    {
        return $this->belongsTo(ClienteUsuario::class);
    }

    public function contacto(): BelongsTo
    {
        return $this->belongsTo(Contacto::class);
    }

    public function zonaReparto(): BelongsTo
    {
        return $this->belongsTo(ZonaReparto::class);
    }

    public function ciudad(): BelongsTo
    {
        return $this->belongsTo(Ciudad::class);
    }
}
