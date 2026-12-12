<?php

namespace App\Support\Etiquetas;

use App\Models\Pieza;
use App\Models\User;
use App\Support\Calendario\Calendario;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * MSG-22 "No tengo el kit: escribir a mano" y LOG-22 Regularización de etiquetas.
 *
 * Último recurso sin impresora: el mensajero escribe el número con marcador (12346-5 · 1/2) en dos
 * caras de la caja y saca una foto. La pieza queda con "Número a mano" y no se consolida ni se
 * manifiesta hasta que en la oficina le pegan el sticker definitivo y lo escanean.
 */
class EtiquetasManuales
{
    public const MOTIVOS = ['PERDIDA' => 'Impresora perdida', 'DANADA' => 'Dañada', 'SIN_PAPEL' => 'Sin papel', 'SIN_BATERIA' => 'Sin batería', 'SIN_KIT' => 'Sin stickers del kit'];

    /** Lo que hay que escribir en el paquete: número-dígito · pieza/total. */
    public static function texto(Pieza $p): string
    {
        $g = $p->guia;

        return $g->numero.'-'.($g->digito_verif ?? $g->numero % 7).' · '.$p->nro_pieza.'/'.$g->total_piezas;
    }

    public function registrar(Pieza $p, User $u, UploadedFile $foto, string $motivo): object
    {
        // IMPRESA solo dice que se generó la etiqueta del sistema; sin impresora puede no estar pegada.
        if ($p->etiqueta_estado === 'PRENUMERADA') {
            throw ValidationException::withMessages(['pieza' => "La pieza {$p->codigo} ya tiene el sticker {$p->etiqueta_codigo}."]);
        }
        if (DB::table('etiqueta_manual')->where('pieza_id', $p->id)->whereNull('regularizada_en')->exists()) {
            throw ValidationException::withMessages(['pieza' => "La pieza {$p->codigo} ya tiene el número escrito a mano."]);
        }

        return DB::transaction(function () use ($p, $u, $foto, $motivo) {
            $id = DB::table('etiqueta_manual')->insertGetId(['pieza_id' => $p->id, 'user_id' => $u->id, 'texto_escrito' => self::texto($p),
                'foto_url' => $foto->store("etiquetas-manuales/{$p->guia_id}", 'local'), 'motivo' => $motivo, 'creada_en' => now()->format('Y-m-d H:i:s')]);
            $p->update(['etiqueta_estado' => 'MANUAL']);

            return DB::table('etiqueta_manual')->find($id);
        });
    }

    /** LOG-22: pendientes (de una sucursal, por la guía), los más viejos primero. */
    public function pendientes(?array $sucursales): Collection
    {
        return $this->consulta($sucursales)->orderBy('em.creada_en')->get()->map(fn ($r) => $this->json($r));
    }

    /** Confirmar: se escaneó el sticker definitivo pegado en la pieza (su código del sistema). */
    public function regularizar(int $id, string $codigoLeido, User $u): array
    {
        $em = DB::table('etiqueta_manual')->find($id) ?? abort(404);
        $em->regularizada_en === null ?: throw ValidationException::withMessages(['etiqueta' => 'Esta pieza ya está regularizada.']);
        $p = Pieza::with('guia')->findOrFail($em->pieza_id);
        if (strtoupper(trim($codigoLeido)) !== strtoupper($p->codigo)) {
            throw ValidationException::withMessages(['codigo' => "Ese código no es el de la pieza {$p->codigo}: escanea el sticker que imprimiste para ella."]);
        }
        DB::transaction(function () use ($em, $p, $u) {
            DB::table('etiqueta_manual')->where('id', $em->id)->update(['regularizada_en' => now()->format('Y-m-d H:i:s'), 'regularizada_por' => $u->id, 'forma' => 'IMPRESA']);
            $p->update(['etiqueta_estado' => 'IMPRESA', 'etiqueta_impresa' => true]);
        });

        return $this->json($this->consulta(null)->where('em.id', $id)->first());
    }

    public function obtener(int $id): object
    {
        return DB::table('etiqueta_manual')->find($id) ?? abort(404);
    }

    public static function foto(object $em)
    {
        return Storage::disk('local')->response($em->foto_url);
    }

    private function consulta(?array $sucursales)
    {
        return DB::table('etiqueta_manual as em')->join('pieza', 'pieza.id', '=', 'em.pieza_id')->join('guia', 'guia.id', '=', 'pieza.guia_id')
            ->leftJoin('users', 'users.id', '=', 'em.user_id')
            ->when($sucursales !== null, fn ($q) => $q->whereNull('em.regularizada_en')
                ->where(fn ($w) => $w->whereIn('guia.sucursal_origen_id', $sucursales)->orWhereIn('users.id', DB::table('branch_user')->whereIn('branch_id', $sucursales)->select('user_id'))))
            ->select(['em.*', 'pieza.codigo as pieza_codigo', 'pieza.guia_id', 'guia.numero as guia_numero', 'users.name as mensajero']);
    }

    private function json(object $r): array
    {
        $min = (int) floor((strtotime(now()->format('Y-m-d H:i:s')) - strtotime(substr((string) $r->creada_en, 0, 19))) / 60);

        return [
            'id' => $r->id, 'pieza' => ['id' => $r->pieza_id, 'codigo' => $r->pieza_codigo], 'guia' => ['id' => $r->guia_id, 'numero' => $r->guia_numero],
            'numero_escrito' => $r->texto_escrito, 'mensajero' => $r->mensajero, 'motivo' => $r->motivo, 'motivo_nombre' => self::MOTIVOS[$r->motivo] ?? $r->motivo,
            'creada_en' => Calendario::local($r->creada_en), 'minutos' => $min,
            /** Rojo si pasaron más de 2 horas. */
            'demorada' => $min > 120,
            'regularizada_en' => Calendario::localONull($r->regularizada_en), 'forma' => $r->forma,
            'foto_url' => url("/api/log/etiquetas-manuales/{$r->id}/foto"),
            'sticker_url' => url("/api/log/etiquetas-manuales/{$r->id}/sticker"),
        ];
    }
}
