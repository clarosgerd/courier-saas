<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Support\Web\Marca;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * StageADMIN · ADM-25 Identidad de marca.
 *
 * Logos (horizontal, isotipo cuadrado de 512 px o más —de él sale el favicon—, monocromo para la
 * impresora térmica y fondo del ingreso), colores primario, secundario y de acento con su contraste
 * ("Legible" o el tono sugerido para textos), tipografía, estilo de bordes e historia (nombre
 * comercial, eslogan, año de fundación). Se edita en borrador, se publica para todas las
 * aplicaciones y se puede restaurar la marca anterior; con historial de quién y cuándo.
 */
#[Group('ADM-25 Identidad de marca', weight: 25)]
class MarcaController extends Controller
{
    public function __construct(private Marca $marca) {}

    /** La publicada, el borrador (si hay) y el historial. */
    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->estado()]);
    }

    /** "Guardar borrador" (solo lo que viene). */
    public function update(Request $request): JsonResponse
    {
        $this->marca->guardar($request->validate(Marca::reglas(), ['color_primario.regex' => 'El color tiene que ser hexadecimal, por ejemplo #0F4C81.']), $request->user());

        return response()->json(['data' => $this->estado()]);
    }

    /** Subir un logo o el fondo del ingreso (multipart `archivo`): `logo_horizontal`, `isotipo`, `logo_monocromo` o `fondo_ingreso`. */
    public function subir(Request $request, string $tipo): JsonResponse
    {
        abort_unless(isset(Marca::ARCHIVOS[$tipo]), 404);
        $request->validate(['archivo' => ['required', 'image', 'max:4096']]);
        // Las reglas de cada archivo (tamaño, formato, isotipo cuadrado de 512 px o más).
        Validator::make($request->all(), ['archivo' => Marca::ARCHIVOS[$tipo]['reglas']], ['archivo.dimensions' => $tipo === 'isotipo'
            ? 'El isotipo tiene que ser cuadrado y de al menos 512 × 512 px.' : 'La imagen es demasiado grande.'])->validate();
        $this->marca->subir($tipo, $request->file('archivo'), $request->user());

        return response()->json(['data' => $this->estado()]);
    }

    /** "Publicar marca": se aplica en todas las aplicaciones. */
    public function publicar(Request $request): JsonResponse
    {
        $this->marca->publicar($request->user());

        return response()->json(['data' => $this->estado()]);
    }

    /** "Restaurar marca anterior" (o una versión del historial). */
    public function restaurar(Request $request): JsonResponse
    {
        $d = $request->validate(['version_id' => ['nullable', 'integer']]);
        $this->marca->restaurar($d['version_id'] ?? null, $request->user());

        return response()->json(['data' => $this->estado()]);
    }

    /** El contraste de un color sobre blanco, para la vista previa en vivo. */
    #[QueryParameter('color', type: 'string', required: true, example: '#F2C200')]
    public function contraste(Request $request): JsonResponse
    {
        $d = $request->validate(['color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/']]);

        return response()->json(['data' => Marca::evaluar($d['color'])]);
    }

    private function estado(): array
    {
        $b = $this->marca->borrador();

        return ['publicada' => Marca::json($this->marca->publicada()), 'borrador' => $b ? Marca::json($b) : null, 'historial' => $this->marca->historial()];
    }
}
