<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Feriado de la empresa: nacional (`departamento` null) o de un departamento. Ver
 * `App\Support\Calendario\Calendario`.
 *
 * @property int $id
 * @property Carbon $fecha
 * @property string $nombre
 * @property string|null $departamento
 * @property bool $importado
 */
class Feriado extends Model
{
    protected $table = 'feriado';

    protected $attributes = ['importado' => false];

    protected $fillable = ['fecha', 'nombre', 'departamento', 'importado'];

    protected function casts(): array
    {
        return ['fecha' => 'date', 'importado' => 'boolean'];
    }
}
