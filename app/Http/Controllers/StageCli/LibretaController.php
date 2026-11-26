<?php

namespace App\Http\Controllers\StageCli;

use App\Models\Contacto;
use App\Models\Direccion;
use App\Support\Cli\LibretaCliente;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * StageCLI · CLI-14 Libreta de direcciones y destinatarios (y lo que usan CLI-05/06 al armar un
 * envío). En un cliente corporativo la libreta es del NIT: la comparten todos sus usuarios.
 *
 * - Mis direcciones: las propias (casa, oficina, almacén…). "Sirve para recojo" las ofrece como punto
 *   de recojo; cada una muestra, en solo lectura, las ventanas de recojo que le asignó el courier.
 * - Mis destinatarios: contactos frecuentes con una o varias direcciones de entrega.
 * - Cada dirección lleva su punto en el mapa; la zona de reparto se detecta sola (null = fuera de
 *   cobertura). Foto de la fachada y nota de voz (hasta 60 s) se suben aparte.
 */
#[Group('CLI-14 Libreta', weight: 14)]
class LibretaController extends CliController
{
    public function __construct(private LibretaCliente $libreta) {}

    // ---- Mis direcciones ------------------------------------------------------------------

    #[QueryParameter('recojo', type: 'bool', description: 'Solo las que sirven para recojo (paso 1 de la pre-guía).')]
    public function direcciones(Request $request): JsonResponse
    {
        $request->validate(['recojo' => ['sometimes', 'boolean']]);
        $lista = $this->libreta->consulta($this->cliente($request))
            ->when($request->boolean('recojo'), fn ($q) => $q->where('sirve_recojo', true))
            ->orderByDesc('predeterminada')->orderBy('alias')->orderBy('id')->get();

        return response()->json(['data' => $lista->map(fn (Direccion $d) => $this->libreta->json($d, conVentanas: true))->values()]);
    }

    /** Nueva dirección propia. La primera queda como predeterminada. */
    #[BodyParameter('alias', type: 'string|null', description: 'Casa, Oficina, Almacén…')]
    #[BodyParameter('ciudad_id', type: 'int', required: true)]
    #[BodyParameter('calle', type: 'string', required: true)]
    #[BodyParameter('numero', type: 'string|null')]
    #[BodyParameter('piso_depto', type: 'string|null')]
    #[BodyParameter('zona_barrio', type: 'string|null')]
    #[BodyParameter('referencia', type: 'string|null', description: 'Obligatoria en las direcciones de destinatarios ("puerta verde").')]
    #[BodyParameter('lat', type: 'float', description: 'Punto en el mapa.', required: true)]
    #[BodyParameter('lng', type: 'float', required: true)]
    #[BodyParameter('predeterminada', type: 'bool')]
    #[BodyParameter('sirve_recojo', type: 'bool', description: 'Solo direcciones propias.')]
    #[BodyParameter('contacto_sitio', type: 'string|null')]
    #[BodyParameter('celular_sitio', type: 'string|null')]
    #[BodyParameter('horario_recepcion', type: 'list<array{dias: list<int>, desde: string, hasta: string}>|null', description: 'Horario habitual de recepción: días 1 (lunes) a 7, HH:MM.')]
    public function crearDireccion(Request $request): JsonResponse
    {
        $d = $this->validarDireccion($request, crear: true, deDestinatario: false);
        $direccion = $this->libreta->guardar($this->cliente($request), $this->clienteUsuario($request), $d);

        return response()->json(['data' => $this->libreta->json($this->libreta->conCoordenadas($direccion), conVentanas: true)], 201);
    }

    /** Editar una dirección (propia o de un destinatario). */
    public function editarDireccion(Request $request, int $direccion): JsonResponse
    {
        $dir = $this->direccionDelCliente($request, $direccion);
        $d = $this->validarDireccion($request, crear: false, deDestinatario: $dir->contacto_id !== null);
        $dir = $this->libreta->guardar($this->cliente($request), $this->clienteUsuario($request), $d, $dir);

        return response()->json(['data' => $this->libreta->json($this->libreta->conCoordenadas($dir), conVentanas: $dir->contacto_id === null)]);
    }

    public function eliminarDireccion(Request $request, int $direccion): JsonResponse
    {
        $dir = $this->direccionDelCliente($request, $direccion);
        $cliente = $this->cliente($request);
        DB::transaction(function () use ($dir, $cliente) {
            $dir->delete();
            $this->libreta->reasignarPredeterminada($cliente, $dir);
        });

        return response()->json(['message' => 'Dirección eliminada.']);
    }

    /**
     * Subir la foto de la fachada y/o la nota de voz con indicaciones (multipart). Reemplaza la anterior.
     */
    public function adjuntos(Request $request, int $direccion): JsonResponse
    {
        $dir = $this->direccionDelCliente($request, $direccion);
        $d = $request->validate([
            /** Foto de la fachada: JPG, PNG o WEBP, hasta 5 MB. */
            'foto' => ['required_without:audio', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            /** Nota de voz (hasta 60 s): MP3, M4A, AAC, OGG, WEBM o WAV, hasta 2 MB. */
            'audio' => ['required_without:foto', 'file', 'mimetypes:audio/mpeg,audio/mp4,audio/x-m4a,audio/aac,audio/ogg,audio/webm,video/webm,audio/wav,audio/x-wav', 'max:2048'],
        ]);
        foreach (['foto' => 'foto_url', 'audio' => 'audio_url'] as $campo => $columna) {
            if (isset($d[$campo])) {
                if ($dir->{$columna}) {
                    Storage::disk('local')->delete($dir->{$columna});
                }
                $dir->{$columna} = $d[$campo]->store("direcciones/{$dir->id}", 'local');
            }
        }
        $dir->save();

        return response()->json(['data' => $this->libreta->json($this->libreta->conCoordenadas($dir))]);
    }

    /** Descargar la foto (`foto`) o la nota de voz (`audio`) de una dirección. */
    public function adjunto(Request $request, int $direccion, string $tipo): StreamedResponse
    {
        $dir = $this->direccionDelCliente($request, $direccion);
        $ruta = $tipo === 'foto' ? $dir->foto_url : $dir->audio_url;
        abort_unless($ruta && Storage::disk('local')->exists($ruta), 404);

        return Storage::disk('local')->response($ruta);
    }

    // ---- Mis destinatarios ----------------------------------------------------------------

    #[QueryParameter('q', type: 'string', description: 'Busca por nombre, celular o empresa (combobox de destinatarios frecuentes).')]
    public function destinatarios(Request $request): JsonResponse
    {
        $f = $request->validate(['q' => ['sometimes', 'string', 'max:100']]);
        $cliente = $this->cliente($request);
        $lista = Contacto::where('cliente_id', $cliente->id)->withCount('direcciones')
            ->addSelect(['ultimo_envio' => DB::table('guia')->join('direccion', 'direccion.id', '=', 'guia.direccion_entrega_id')
                ->whereColumn('direccion.contacto_id', 'contacto.id')->selectRaw('max(guia.created_at)')])
            ->when($f['q'] ?? null, fn ($q, $t) => $q->where(fn ($w) => $w->where('nombre', 'ilike', "%{$t}%")
                ->orWhere('empresa', 'ilike', "%{$t}%")
                ->when(preg_replace('/\D/', '', $t), fn ($w, $digitos) => $w->orWhere('celular', 'like', "%{$digitos}%"))))
            ->orderByRaw('ultimo_envio desc nulls last')->orderBy('nombre')->limit(200)->get();

        return response()->json(['data' => $lista->map(fn (Contacto $c) => $this->destinatarioJson($c))->values()]);
    }

    /** Un destinatario con sus direcciones. */
    public function destinatario(Request $request, int $destinatario): JsonResponse
    {
        return response()->json(['data' => $this->destinatarioJson($this->contactoDelCliente($request, $destinatario), conDirecciones: true)]);
    }

    /** Nuevo destinatario, opcionalmente con sus direcciones (`direcciones[]`). */
    #[BodyParameter('nombre', type: 'string', required: true)]
    #[BodyParameter('celular', type: 'string', description: 'Se usa para el seguimiento por WhatsApp.', required: true)]
    #[BodyParameter('empresa', type: 'string|null')]
    #[BodyParameter('email', type: 'string|null')]
    #[BodyParameter('tipo_documento_codigo', type: 'string|null', description: 'CI, PAS o CE.')]
    #[BodyParameter('nro_documento', type: 'string|null', description: 'Obligatorio al enviarle algo asegurado.')]
    #[BodyParameter('nit', type: 'string|null')]
    #[BodyParameter('direcciones', type: 'list<array{alias?: string|null, ciudad_id: int, calle: string, numero?: string|null, referencia: string, lat: float, lng: float, horario_recepcion?: list<array{dias: list<int>, desde: string, hasta: string}>|null}>', description: 'Hasta 10 direcciones de entrega.')]
    public function crearDestinatario(Request $request): JsonResponse
    {
        $d = $this->validarDestinatario($request, crear: true);
        $cliente = $this->cliente($request);
        $autor = $this->clienteUsuario($request);

        $contacto = DB::transaction(function () use ($d, $cliente, $autor) {
            $contacto = Contacto::create(collect($d)->except('direcciones')->all() + ['cliente_id' => $cliente->id, 'cliente_usuario_id' => $autor->id]);
            foreach ($d['direcciones'] ?? [] as $dir) {
                $this->libreta->guardar($cliente, $autor, $dir, contacto: $contacto);
            }

            return $contacto;
        });

        return response()->json(['data' => $this->destinatarioJson($contacto->loadCount('direcciones'), conDirecciones: true)], 201);
    }

    public function editarDestinatario(Request $request, int $destinatario): JsonResponse
    {
        $contacto = $this->contactoDelCliente($request, $destinatario);
        $contacto->update($this->validarDestinatario($request, crear: false));

        return response()->json(['data' => $this->destinatarioJson($contacto->loadCount('direcciones'), conDirecciones: true)]);
    }

    /** Eliminar un destinatario (y sus direcciones). Los envíos ya hechos no cambian. */
    public function eliminarDestinatario(Request $request, int $destinatario): JsonResponse
    {
        $contacto = $this->contactoDelCliente($request, $destinatario);
        DB::transaction(function () use ($contacto) {
            $contacto->direcciones()->delete();
            $contacto->delete();
        });

        return response()->json(['message' => 'Destinatario eliminado.']);
    }

    /** Agregar una dirección de entrega a un destinatario. */
    #[BodyParameter('alias', type: 'string|null', description: 'Casa, Oficina, Almacén…')]
    #[BodyParameter('ciudad_id', type: 'int', required: true)]
    #[BodyParameter('calle', type: 'string', required: true)]
    #[BodyParameter('numero', type: 'string|null')]
    #[BodyParameter('piso_depto', type: 'string|null')]
    #[BodyParameter('zona_barrio', type: 'string|null')]
    #[BodyParameter('referencia', type: 'string|null', description: 'Obligatoria en las direcciones de destinatarios ("puerta verde").')]
    #[BodyParameter('lat', type: 'float', description: 'Punto en el mapa.', required: true)]
    #[BodyParameter('lng', type: 'float', required: true)]
    #[BodyParameter('predeterminada', type: 'bool')]
    #[BodyParameter('sirve_recojo', type: 'bool', description: 'Solo direcciones propias.')]
    #[BodyParameter('contacto_sitio', type: 'string|null')]
    #[BodyParameter('celular_sitio', type: 'string|null')]
    #[BodyParameter('horario_recepcion', type: 'list<array{dias: list<int>, desde: string, hasta: string}>|null', description: 'Horario habitual de recepción: días 1 (lunes) a 7, HH:MM.')]
    public function crearDireccionDestinatario(Request $request, int $destinatario): JsonResponse
    {
        $contacto = $this->contactoDelCliente($request, $destinatario);
        $d = $this->validarDireccion($request, crear: true, deDestinatario: true);
        $dir = $this->libreta->guardar($this->cliente($request), $this->clienteUsuario($request), $d, contacto: $contacto);

        return response()->json(['data' => $this->libreta->json($this->libreta->conCoordenadas($dir))], 201);
    }

    // ---- interno --------------------------------------------------------------------------

    private function validarDireccion(Request $request, bool $crear, bool $deDestinatario): array
    {
        $v = validator($request->all(), LibretaCliente::reglas($crear, $deDestinatario), [], [
            'ciudad_id' => 'ciudad', 'lat' => 'punto en el mapa', 'lng' => 'punto en el mapa',
        ]);
        $v->after(fn ($v) => LibretaCliente::validarHorario($v));

        return $v->validate();
    }

    private function validarDestinatario(Request $request, bool $crear): array
    {
        $req = $crear ? 'required' : 'sometimes';
        $v = validator($request->all(), [
            'nombre' => [$req, 'string', 'max:150'],
            /** Se usa para el seguimiento por WhatsApp. */
            'celular' => [$req, 'string', 'max:20', 'regex:/^\+?[\d\s-]{7,20}$/'],
            'empresa' => ['sometimes', 'nullable', 'string', 'max:150'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'tipo_documento_codigo' => ['sometimes', 'nullable', Rule::exists('tipo_documento', 'codigo')],
            /** CI: obligatorio al enviarle algo asegurado. */
            'nro_documento' => ['sometimes', 'nullable', 'string', 'max:20'],
            'nit' => ['sometimes', 'nullable', 'string', 'max:20'],
            ...($crear ? ['direcciones' => ['sometimes', 'array', 'max:10'], ...LibretaCliente::reglas(true, true, 'direcciones.*.')] : []),
        ], [], ['tipo_documento_codigo' => 'tipo de documento', 'nro_documento' => 'número de documento']);
        $v->after(function ($v) {
            foreach (array_keys((array) data_get($v->getData(), 'direcciones', [])) as $i) {
                LibretaCliente::validarHorario($v, "direcciones.{$i}.");
            }
        });

        return $v->validate();
    }

    private function destinatarioJson(Contacto $c, bool $conDirecciones = false): array
    {
        return [
            'id' => $c->id, 'nombre' => $c->nombre, 'empresa' => $c->empresa, 'celular' => $c->celular, 'email' => $c->email,
            'documento' => $c->nro_documento ? ['tipo' => $c->tipo_documento_codigo, 'numero' => $c->nro_documento] : null,
            'nit' => $c->nit,
            'direcciones_count' => (int) ($c->direcciones_count ?? 0),
            /** Fecha del último envío a este destinatario (null = nunca). */
            'ultimo_envio' => $c->ultimo_envio ? substr((string) $c->ultimo_envio, 0, 10) : null,
            ...($conDirecciones ? ['direcciones' => $this->libreta->consulta($c->cliente()->first(), $c->id)
                ->orderByDesc('predeterminada')->orderBy('id')->get()->map(fn (Direccion $d) => $this->libreta->json($d))->values()] : []),
        ];
    }

    /** Del cliente de la sesión o 404 (nunca se revela que existe en otro cliente). */
    private function direccionDelCliente(Request $request, int $id): Direccion
    {
        return $this->libreta->delCliente($this->cliente($request))->findOrFail($id);
    }

    private function contactoDelCliente(Request $request, int $id): Contacto
    {
        return Contacto::where('cliente_id', $this->cliente($request)->id)->findOrFail($id);
    }
}
