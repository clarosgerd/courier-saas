<?php

namespace App\Http\Controllers\StageCli;

use App\Models\Guia;
use App\Support\Cli\DevolucionCliente;
use App\Support\Cli\LibretaCliente;
use App\Support\Cli\PreGuiaCliente;
use App\Support\Pagos\CobrosQr;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageCLI · CLI-17 Crear devolución: guía de retorno desde un envío entregado, del que devuelve de
 * vuelta al cliente. `GET` trae lo necesario para prellenar la pantalla; `POST` la crea (con su
 * recojo) y `enviar-enlace` le manda al que devuelve el seguimiento por WhatsApp.
 */
#[Group('CLI-17 Devoluciones', weight: 17)]
class DevolucionController extends CliController
{
    public function __construct(private DevolucionCliente $devoluciones) {}

    public function show(Request $request, string $guia): JsonResponse
    {
        return response()->json(['data' => $this->devoluciones->datos($this->cliente($request), $this->guiaDelCliente($request, $guia))]);
    }

    #[BodyParameter('paga', type: "'REMITENTE'|'DEVUELVE'", description: 'Quién paga el retorno: el cliente (a crédito si tiene, si no con QR) o el que devuelve (al mensajero en el recojo).', required: true)]
    #[BodyParameter('piezas', type: 'list<string>', description: 'Códigos de las piezas que se devuelven (default: todas).')]
    #[BodyParameter('devuelve', type: 'array{nombre: string, celular: string, direccion?: array<string, mixed>}', description: 'Quién devuelve y dónde se recoge (los campos de una dirección de la libreta; prellenada con la de entrega).', required: true)]
    #[BodyParameter('recojo', type: "array{modo: 'DIRECCION'|'SUCURSAL', fecha?: string, desde?: string, hasta?: string, sucursal_id?: int, nota?: string}", required: true)]
    #[BodyParameter('destino', type: 'array{direccion_id?: int, sucursal_id?: int}', description: 'A qué dirección del cliente vuelve, o la sucursal donde la retira.', required: true)]
    #[BodyParameter('servicio_id', type: 'int|null', description: 'Default: el de la guía original.')]
    #[BodyParameter('motivo', type: 'string|null')]
    public function store(Request $request, PreGuiaCliente $preguias, CobrosQr $cobros, string $guia): JsonResponse
    {
        $original = $this->guiaDelCliente($request, $guia);
        $porDireccion = $request->input('recojo.modo', 'DIRECCION') === 'DIRECCION';
        $v = validator($request->all(), [
            'paga' => ['required', Rule::in(['REMITENTE', 'DEVUELVE'])],
            'piezas' => ['nullable', 'array', 'min:1'], 'piezas.*' => ['string', 'distinct'],
            'devuelve' => ['required', 'array'],
            'devuelve.nombre' => ['required', 'string', 'max:150'],
            'devuelve.celular' => ['required', 'string', 'regex:/^\+?[\d\s-]{7,20}$/'],
            'devuelve.direccion' => [$porDireccion ? 'required' : 'nullable', 'array'],
            ...($porDireccion ? LibretaCliente::reglas(true, true, 'devuelve.direccion.') : []),
            'recojo' => ['required', 'array'],
            'recojo.modo' => ['required', Rule::in(['DIRECCION', 'SUCURSAL'])],
            'recojo.fecha' => [$porDireccion ? 'required' : 'nullable', 'date_format:Y-m-d'],
            'recojo.desde' => [$porDireccion ? 'required' : 'nullable', 'date_format:H:i'],
            'recojo.hasta' => [$porDireccion ? 'required' : 'nullable', 'date_format:H:i', 'after:recojo.desde'],
            'recojo.sucursal_id' => ['required_if:recojo.modo,SUCURSAL', 'nullable', 'integer'],
            'recojo.nota' => ['nullable', 'string', 'max:500'],
            'destino' => ['required', 'array'],
            'destino.direccion_id' => ['required_without:destino.sucursal_id', 'nullable', 'integer'],
            'destino.sucursal_id' => ['nullable', 'integer'],
            'servicio_id' => ['nullable', 'integer'],
            'motivo' => ['nullable', 'string', 'max:300'],
        ], [], ['devuelve.direccion.lat' => 'punto en el mapa', 'devuelve.direccion.lng' => 'punto en el mapa', 'devuelve.direccion.referencia' => 'referencia']);
        $d = $v->validate();
        if ($porDireccion) {
            $primera = $preguias->primeraFecha();
            if ($d['recojo']['fecha'] < $primera['fecha']) {
                throw ValidationException::withMessages(['recojo.fecha' => $primera['motivo'] ?? 'Esa fecha ya pasó.']);
            }
        }

        $cliente = $this->cliente($request);
        $usuario = $this->clienteUsuario($request);
        $retorno = $this->devoluciones->crear($cliente, $usuario, $original, $d);
        $qr = $retorno->medio_pago_previsto === 'QR' ? $cobros->emitirSiSePuede($cliente, $retorno, 'GUIA', (float) $retorno->importe_total, $usuario) : null;
        $recojo = $retorno->solicitudesRecojo()->latest('solicitud_recojo.id')->first();

        return response()->json(['data' => [
            'guia' => [
                'id' => $retorno->id, 'numero' => $retorno->numero, 'estado' => $retorno->estado, 'total' => (float) $retorno->importe_total,
                'medio_pago' => $retorno->medio_pago_previsto, 'guia_original' => $original->numero,
            ],
            'recojo' => $recojo ? ['solicitud_id' => $recojo->id, 'desde' => substr((string) $recojo->getRawOriginal('ventana_desde'), 0, 16), 'hasta' => substr((string) $recojo->getRawOriginal('ventana_hasta'), 0, 16)] : null,
            'qr' => $qr ? CobrosQr::json($qr) : null,
            'enlaces' => [
                'etiquetas' => url("/api/cli/envios/{$retorno->id}/etiquetas"),
                'seguimiento' => url('/?guia='.urlencode((string) $retorno->numero)),
            ],
        ]], 201);
    }

    /** "Enviar enlace al cliente por WhatsApp": al que devuelve, con el seguimiento. */
    public function enviarEnlace(Request $request, string $guia): JsonResponse
    {
        $retorno = $this->guiaDelCliente($request, $guia);
        if (! $retorno->es_retorno) {
            throw ValidationException::withMessages(['guia' => 'No es una guía de devolución.']);
        }

        return response()->json(['message' => 'Le enviamos el enlace por WhatsApp.', 'enlace' => $this->devoluciones->enviarEnlace($retorno)]);
    }

    private function guiaDelCliente(Request $request, string $id): Guia
    {
        abort_unless(Str::isUuid($id), 404);

        return Guia::where('cliente_id', $this->cliente($request)->id)->findOrFail($id);
    }
}
