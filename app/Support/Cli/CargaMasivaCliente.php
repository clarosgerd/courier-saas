<?php

namespace App\Support\Cli;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\CargaMasiva;
use App\Models\CargaMasivaFila;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Guia;
use App\Models\Servicio;
use App\Models\TipoEmbalaje;
use App\Models\ZonaReparto;
use App\Support\Tarifas\CotizadorEnvio;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Writer\XLSX\Writer;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/**
 * StageCLI · CLI-13 Carga masiva desde Excel.
 *
 * 1. Plantilla (`plantilla()`): una hoja "Envíos" con las columnas y un ejemplo, y una hoja
 *    "Códigos" con ciudades, sucursales, servicios y embalajes válidos.
 * 2. Subir (`cargar()`): lee el archivo (XLSX o CSV, hasta 500 filas) y valida cada fila con su
 *    tarifa: VALIDA, ADVERTENCIA (se crea igual, ej. dirección sin punto en el mapa) o ERROR (no se
 *    crea hasta corregirla). Las celdas se corrigen una por una (`corregir()`).
 * 3. Confirmar: las guías se crean en segundo plano (`procesar()`, job `ProcesarCargaMasiva`) con
 *    el mismo camino que una pre-guía (`PreGuiaCliente`); al final, las etiquetas en un solo PDF.
 */
class CargaMasivaCliente
{
    public const MAX_FILAS = 500;

    /** Columnas de la plantilla: clave => [título, obligatoria]. */
    public const COLUMNAS = [
        'destinatario' => ['Destinatario', true],
        'celular' => ['Celular', true],
        'ci' => ['CI destinatario', false],
        'ciudad' => ['Ciudad destino', true],
        'direccion' => ['Dirección', false],
        'zona' => ['Zona o barrio', false],
        'referencia' => ['Referencia', false],
        'lat' => ['Latitud', false],
        'lng' => ['Longitud', false],
        'retira_sucursal' => ['Retira en sucursal', false],
        'servicio' => ['Servicio', false],
        'embalaje' => ['Embalaje', false],
        'piezas' => ['Piezas', false],
        'peso_kg' => ['Peso por pieza (kg)', true],
        'largo_cm' => ['Largo (cm)', false],
        'ancho_cm' => ['Ancho (cm)', false],
        'alto_cm' => ['Alto (cm)', false],
        'contenido' => ['Contenido', false],
        'monto_cod' => ['Contra entrega (Bs)', false],
        'pedido' => ['Nº de pedido', false],
        // Seguro (opcional): valor a asegurar y categoría FRAGIL o GENERAL (electrónicos, desde la pre-guía: van con sus artículos).
        'valor_asegurado' => ['Valor asegurado (Bs)', false],
        'seguro_categoria' => ['Seguro: categoría', false],
    ];

    /** @var array<string, mixed>|null catálogos para validar (una vez por carga) */
    private ?array $ctx = null;

    public function __construct(private CotizadorEnvio $cotizador, private PreGuiaCliente $preguias) {}

    // ---- 1. Plantilla -----------------------------------------------------------------------

    /** @return string ruta absoluta del XLSX (temporal) */
    public function plantilla(Cliente $cliente): string
    {
        $ruta = Storage::disk('local')->path('cargas/plantilla-'.Str::uuid().'.xlsx');
        @mkdir(dirname($ruta), 0775, true);
        $negrita = new Style(fontBold: true);

        $w = new Writer;
        $w->openToFile($ruta);
        $w->getCurrentSheet()->setName('Envíos');
        $w->addRow(Row::fromValuesWithStyle(array_map(fn ($c) => $c[0].($c[1] ? ' *' : ''), self::COLUMNAS), $negrita));
        $ciudad = Ciudad::where('activo', true)->orderBy('nombre')->value('nombre') ?? 'La Paz';
        $w->addRow(Row::fromValues(['Ana Flores', '76543298', '7845123', $ciudad, 'Av. Arce 2450', 'Sopocachi', 'Edificio Torre Sol, puerta de vidrio',
            -16.51, -68.12, '', '', 'CAJA', 1, 2.5, 30, 20, 15, 'Ropa', '', 'PED-1001', '', '']));

        $w->addNewSheetAndMakeItCurrent()->setName('Códigos');
        $w->addRow(Row::fromValuesWithStyle(['Qué', 'Código', 'Nombre', 'Nota'], $negrita));
        foreach (Ciudad::where('activo', true)->orderBy('nombre')->get() as $c) {
            $w->addRow(Row::fromValues(['Ciudad', $c->codigo, $c->nombre, 'En "Ciudad destino" va el nombre o el código']));
        }
        foreach (Branch::where('activa', true)->orderBy('name')->get() as $b) {
            $w->addRow(Row::fromValues(['Sucursal', $b->abreviatura, $b->name, 'Para "Retira en sucursal" (sin dirección)']));
        }
        foreach (Servicio::paraCliente($cliente)->orderBy('nombre')->get() as $s) {
            $w->addRow(Row::fromValues(['Servicio', $s->codigo, $s->nombre, 'Vacío = el servicio elegido para toda la carga']));
        }
        foreach (TipoEmbalaje::orderBy('codigo')->get() as $t) {
            $w->addRow(Row::fromValues(['Embalaje', $t->codigo, $t->descripcion, $t->requiere_dimensiones ? '' : 'Sin medidas, hasta '.(float) $t->peso_maximo_kg.' kg']));
        }
        $w->close();

        return $ruta;
    }

    // ---- 2. Subir y validar -----------------------------------------------------------------

    /** Lee el archivo, crea la carga y valida cada fila. */
    public function cargar(CargaMasiva $carga, string $rutaArchivo, string $extension): CargaMasiva
    {
        $filas = $this->leer($rutaArchivo, $extension);
        if (! $filas) {
            throw ValidationException::withMessages(['archivo' => 'El archivo no tiene filas con envíos (la primera fila son los títulos).']);
        }
        if (count($filas) > self::MAX_FILAS) {
            throw ValidationException::withMessages(['archivo' => 'Una carga admite hasta '.self::MAX_FILAS.' filas: dividí el archivo.']);
        }

        DB::transaction(function () use ($carga, $filas) {
            $carga->save();
            foreach ($filas as $nro => $datos) {
                $fila = new CargaMasivaFila(['carga_id' => $carga->id, 'nro_fila' => $nro, 'datos' => $datos]);
                $this->validar($carga, $fila)->save();
            }
            $carga->update(['total_filas' => count($filas)]);
        });

        return $carga;
    }

    /** Corrige celdas de una fila (edición en línea) y la vuelve a validar. */
    public function corregir(CargaMasiva $carga, CargaMasivaFila $fila, array $celdas): CargaMasivaFila
    {
        $fila->datos = [...$fila->datos, ...collect($celdas)->only(array_keys(self::COLUMNAS))->map(fn ($v) => $v === null ? '' : trim((string) $v))->all()];

        return tap($this->validar($carga, $fila))->save();
    }

    /** Vuelve a validar todas las filas sin guía (ej. cambió el servicio por defecto o el origen). */
    public function revalidar(CargaMasiva $carga): void
    {
        $carga->filas()->whereNull('guia_id')->orderBy('nro_fila')->each(fn (CargaMasivaFila $f) => $this->validar($carga, $f)->save());
    }

    /**
     * Valida una fila (y calcula su tarifa).
     */
    public function validar(CargaMasiva $carga, CargaMasivaFila $fila): CargaMasivaFila
    {
        $ctx = $this->contexto($carga);
        $d = $fila->datos;
        $m = [];
        $error = function (string $campo, string $msg) use (&$m) {
            $m[] = ['campo' => $campo, 'tipo' => 'ERROR', 'mensaje' => $msg];
        };
        $aviso = function (string $campo, string $msg) use (&$m) {
            $m[] = ['campo' => $campo, 'tipo' => 'ADVERTENCIA', 'mensaje' => $msg];
        };
        $v = fn (string $k) => trim((string) ($d[$k] ?? ''));
        $num = fn (string $k) => $v($k) === '' ? null : (is_numeric(str_replace(',', '.', $v($k))) ? (float) str_replace(',', '.', $v($k)) : false);

        foreach (self::COLUMNAS as $k => [$titulo, $obligatoria]) {
            if ($obligatoria && $v($k) === '') {
                $error($k, "Falta {$titulo}.");
            }
        }
        if ($v('celular') !== '' && ! preg_match('/^\+?[\d\s-]{7,20}$/', $v('celular'))) {
            $error('celular', 'Celular inválido.');
        }
        $ciudad = $v('ciudad') === '' ? null : ($ctx['ciudades'][mb_strtolower($v('ciudad'))] ?? null);
        if ($v('ciudad') !== '' && ! $ciudad) {
            $error('ciudad', "No conocemos la ciudad \"{$v('ciudad')}\".");
        }
        $sucursal = null;
        if ($v('retira_sucursal') !== '') {
            $sucursal = $ctx['sucursales'][mb_strtolower($v('retira_sucursal'))] ?? null;
            if (! $sucursal) {
                $error('retira_sucursal', "No hay una sucursal \"{$v('retira_sucursal')}\".");
            }
            if ($sucursal && $ciudad && $sucursal->ciudad_id !== $ciudad->id) {
                $error('retira_sucursal', "La sucursal {$sucursal->abreviatura} no está en {$ciudad->nombre}.");
            }
        } else {
            if ($v('direccion') === '') {
                $error('direccion', 'Falta la dirección (o la sucursal donde retira).');
            }
            if ($v('referencia') === '') {
                $error('referencia', 'Falta la referencia para el mensajero.');
            }
        }
        $servicio = $v('servicio') !== '' ? ($ctx['servicios'][mb_strtolower($v('servicio'))] ?? null) : $ctx['servicio_defecto'];
        if ($v('servicio') !== '' && ! $servicio) {
            $error('servicio', "El servicio \"{$v('servicio')}\" no está disponible para tu cuenta.");
        } elseif (! $servicio) {
            $error('servicio', 'Indica el servicio (en la fila o para toda la carga).');
        }
        $embalaje = $v('embalaje') !== '' ? ($ctx['embalajes'][mb_strtoupper($v('embalaje'))] ?? null) : null;
        if ($v('embalaje') !== '' && ! $embalaje) {
            $error('embalaje', "Embalaje desconocido: \"{$v('embalaje')}\".");
        }
        $piezas = $v('piezas') === '' ? 1 : (ctype_digit($v('piezas')) ? (int) $v('piezas') : 0);
        if ($piezas < 1 || $piezas > CreateGuiaAction::MAX_PIEZAS) {
            $error('piezas', 'Piezas: un número de 1 a '.CreateGuiaAction::MAX_PIEZAS.'.');
        }
        foreach (['peso_kg', 'largo_cm', 'ancho_cm', 'alto_cm', 'monto_cod', 'lat', 'lng', 'valor_asegurado'] as $k) {
            if ($num($k) === false) {
                $error($k, 'Tiene que ser un número.');
            }
        }
        $peso = $num('peso_kg');
        if (is_float($peso) && $peso <= 0) {
            $error('peso_kg', 'El peso tiene que ser mayor a 0.');
        }
        if ($embalaje && $embalaje->peso_maximo_kg !== null && is_float($peso) && $peso > (float) $embalaje->peso_maximo_kg) {
            $error('peso_kg', 'Un '.mb_strtolower($embalaje->descripcion).' admite hasta '.(float) $embalaje->peso_maximo_kg.' kg.');
        }
        $lat = $num('lat');
        $lng = $num('lng');
        $conPunto = is_float($lat) && is_float($lng);
        if (! $sucursal && ($lat === null) !== ($lng === null)) {
            $error('lat', 'Latitud y longitud van juntas.');
        } elseif (! $sucursal && ! $conPunto && $v('direccion') !== '') {
            $aviso('lat', 'Dirección sin punto en el mapa: el courier la ubicará antes de salir a entregar.');
        }
        if ($v('pedido') !== '' && $carga->exists && CargaMasivaFila::where('carga_id', $carga->id)->where('nro_fila', '<', $fila->nro_fila)
            ->whereRaw("datos->>'pedido' = ?", [$v('pedido')])->exists()) {
            $aviso('pedido', "El pedido {$v('pedido')} está repetido en la carga.");
        }

        // Seguro: categoría FRAGIL o GENERAL, contenido y CI del destinatario (solo se le entrega a él).
        $seguro = null;
        if (is_float($num('valor_asegurado')) && $num('valor_asegurado') > 0) {
            $categoria = mb_strtoupper($v('seguro_categoria') ?: 'GENERAL');
            if ($categoria === 'ELECTRONICO') {
                $error('seguro_categoria', 'Los electrónicos se aseguran desde la pre-guía (con cada artículo, serie o IMEI).');
            } elseif (! in_array($categoria, ['FRAGIL', 'GENERAL'], true)) {
                $error('seguro_categoria', 'Categoría de seguro: FRAGIL o GENERAL.');
            }
            if ($v('contenido') === '') {
                $error('contenido', 'Para asegurar, describí el contenido.');
            }
            if ($v('ci') === '') {
                $error('ci', 'Un envío asegurado se entrega solo al destinatario con su CI: falta el CI.');
            }
            if ($servicio && ! $servicio->admite_seguro) {
                $error('valor_asegurado', "El servicio {$servicio->nombre} no admite seguro.");
            }
            $seguro = ['categoria' => $categoria, 'valor_asegurado' => $num('valor_asegurado'), 'contenido' => $v('contenido')];
        }

        // Tarifa (y cobertura) solo si lo demás está bien.
        $total = null;
        $hayError = collect($m)->contains('tipo', 'ERROR');
        if (! $hayError && $servicio && $ciudad && $ctx['ciudad_origen']) {
            $punto = $conPunto ? sprintf('SRID=4326;POINT(%F %F)', $lng, $lat) : null;
            if ($punto && ! $sucursal && ($ctx['ciudades_con_zonas'][$ciudad->id] ?? false)
                && ! DB::selectOne('select fn_zona_de_punto(?::geography) as id', [$punto])->id) {
                $error('lat', 'Fuera de cobertura: el punto no cae en ninguna zona de reparto.');
            } else {
                $c = $this->cotizador->cotizar([
                    'cliente' => $ctx['cliente'], 'servicio' => $servicio, 'ciudad_origen_id' => $ctx['ciudad_origen'], 'ciudad_destino_id' => $sucursal?->ciudad_id ?? $ciudad->id,
                    'sucursal_origen' => $ctx['sucursal_origen'], 'punto_entrega' => $sucursal ? null : $punto,
                    'piezas' => $this->piezas($d, $embalaje, $piezas), 'modalidad_pago' => ($num('monto_cod') ?: 0) > 0 ? 'COD' : 'PREPAGO', 'monto_cod' => $num('monto_cod') ?: 0,
                    'seguro' => $seguro,
                ]);
                if ($c['excede_peso']) {
                    $error('peso_kg', $c['excede_peso']);
                } elseif ($c['tiene_tarifa']) {
                    $total = $c['total'];
                } else {
                    $error('servicio', "El servicio {$servicio->nombre} no hace esa ruta.");
                }
            }
        } elseif (! $ctx['ciudad_origen']) {
            $error('origen', 'La carga no tiene origen: elige la dirección de recojo o la sucursal.');
        }

        $fila->fill([
            'estado' => collect($m)->contains('tipo', 'ERROR') ? 'ERROR' : (collect($m)->contains('tipo', 'ADVERTENCIA') ? 'ADVERTENCIA' : 'VALIDA'),
            'mensajes' => $m ?: null,
            'total' => $total,
        ]);

        return $fila;
    }

    // ---- 3. Crear las guías -----------------------------------------------------------------

    /** Crea las guías de las filas válidas (y con advertencia) que todavía no tienen. */
    public function procesar(CargaMasiva $carga): void
    {
        $conf = $carga->confirmacion;
        $usuario = $carga->clienteUsuario;
        $cliente = $carga->cliente;
        $ctx = $this->contexto($carga);

        $carga->filas()->whereIn('estado', ['VALIDA', 'ADVERTENCIA'])->whereNull('guia_id')->orderBy('nro_fila')
            ->each(function (CargaMasivaFila $fila) use ($carga, $conf, $usuario, $cliente, $ctx) {
                $d = $fila->datos;
                $v = fn (string $k) => trim((string) ($d[$k] ?? ''));
                $n = fn (string $k) => $v($k) === '' ? null : (float) str_replace(',', '.', $v($k));
                $sucursal = $v('retira_sucursal') !== '' ? ($ctx['sucursales'][mb_strtolower($v('retira_sucursal'))] ?? null) : null;
                $servicio = $v('servicio') !== '' ? ($ctx['servicios'][mb_strtolower($v('servicio'))] ?? null) : $ctx['servicio_defecto'];
                $embalaje = $v('embalaje') !== '' ? ($ctx['embalajes'][mb_strtoupper($v('embalaje'))] ?? null) : null;
                $ciudad = $ctx['ciudades'][mb_strtolower($v('ciudad'))] ?? null;

                try {
                    $guia = $this->preguias->confirmar($cliente, $usuario, [
                        'entrega_courier' => $carga->direccion_recojo_id ? 'RECOJO' : 'SUCURSAL',
                        'recojo' => $carga->direccion_recojo_id ? ['direccion_id' => $carga->direccion_recojo_id, ...($conf['recojo'] ?? [])] : null,
                        'sucursal_origen_id' => $carga->sucursal_origen_id,
                        'destinatario' => ['nombre' => $v('destinatario'), 'celular' => $v('celular'), 'documento' => $v('ci') ?: null, 'guardar' => false],
                        'entrega' => $sucursal ? ['sucursal_id' => $sucursal->id] : ['direccion' => array_filter([
                            'ciudad_id' => $ciudad?->id, 'calle' => $v('direccion'), 'zona_barrio' => $v('zona') ?: null, 'referencia' => $v('referencia'),
                            'lat' => $n('lat'), 'lng' => $n('lng'),
                        ], fn ($x) => $x !== null), 'guardar_direccion' => false],
                        'piezas' => $this->piezas($d, $embalaje, (int) ($v('piezas') ?: 1)),
                        'servicio_id' => $servicio?->id,
                        'monto_cod' => $n('monto_cod'),
                        'seguro' => ($n('valor_asegurado') ?? 0) > 0 ? ['categoria' => mb_strtoupper($v('seguro_categoria') ?: 'GENERAL'),
                            'valor_asegurado' => $n('valor_asegurado'), 'contenido' => $v('contenido'), 'declaracion' => true] : null,
                        'pago' => ['medio' => $conf['pago']],
                        'factura' => $conf['factura'] ?? null,
                        'imprime_mensajero' => (bool) ($conf['imprime_mensajero'] ?? false),
                    ]);
                    $fila->update(['guia_id' => $guia->id, 'error_creacion' => null, 'total' => $guia->importe_total]);
                    $carga->increment('creadas');
                } catch (\Throwable $e) {
                    $mensaje = $e instanceof ValidationException ? collect($e->errors())->flatten()->implode(' ') : 'No se pudo crear: '.Str::limit($e->getMessage(), 200);
                    $fila->update(['error_creacion' => $mensaje]);
                    $carga->increment('fallidas');
                    report($e);
                }
            });

        $carga->update(['estado' => 'COMPLETADA', 'terminada_en' => now()->format('Y-m-d H:i:s'), 'etiquetas_path' => $this->etiquetas($carga)]);
    }

    /** Las etiquetas de todas las guías creadas, en un solo PDF. */
    public function etiquetas(CargaMasiva $carga): ?string
    {
        $guias = Guia::with(['piezas' => fn ($q) => $q->orderBy('nro_pieza'), 'ciudadOrigen', 'ciudadDestino'])
            ->whereIn('id', $carga->filas()->whereNotNull('guia_id')->orderBy('nro_fila')->pluck('guia_id'))->get()
            ->sortBy(fn (Guia $g) => $g->numero)->values();
        if ($guias->isEmpty()) {
            return null;
        }
        $lote = $guias->map(fn (Guia $g) => ['guia' => $g, 'etiquetas' => $g->piezas->map(fn ($p) => [
            'pieza' => $p, 'qrDataUri' => 'data:image/svg+xml;base64,'.base64_encode(QrCode::size(180)->generate($p->codigo)),
        ])]);
        $ruta = "cargas/{$carga->id}/etiquetas.pdf";
        Storage::disk('local')->put($ruta, Pdf::loadView('labels.lote', ['lote' => $lote])->setPaper([0, 0, 288, 432])->output());

        return $ruta;
    }

    // ---- interno ----------------------------------------------------------------------------

    /** @return array<int, array<string, string>> filas (nro de fila del Excel => celdas por clave) */
    private function leer(string $ruta, string $extension): array
    {
        $reader = $extension === 'csv' ? new CsvReader : new XlsxReader;
        $reader->open($ruta);
        $claves = null;
        $filas = [];
        foreach ($reader->getSheetIterator() as $hoja) {
            $nro = 0;
            foreach ($hoja->getRowIterator() as $row) {
                $nro++;
                $celdas = array_map(fn ($c) => $c instanceof \DateTimeInterface ? $c->format('Y-m-d') : trim((string) $c), $row->toArray());
                if ($claves === null) {
                    $claves = array_map(fn ($t) => $this->clave($t), $celdas);
                    if (! in_array('destinatario', $claves, true)) {
                        $reader->close();
                        throw ValidationException::withMessages(['archivo' => 'La primera fila tiene que ser la de títulos de la plantilla (falta "Destinatario").']);
                    }

                    continue;
                }
                if (! array_filter($celdas, fn ($c) => $c !== '')) {
                    continue; // fila vacía
                }
                $datos = array_fill_keys(array_keys(self::COLUMNAS), '');
                foreach ($claves as $i => $clave) {
                    if ($clave && isset($celdas[$i])) {
                        $datos[$clave] = $celdas[$i];
                    }
                }
                $filas[$nro] = $datos;
            }
            break; // solo la primera hoja
        }
        $reader->close();

        return $filas;
    }

    /** Título de columna → clave ("Peso por pieza (kg) *" → peso_kg). */
    private function clave(string $titulo): ?string
    {
        $norm = fn (string $t) => Str::of($t)->replace('*', '')->ascii()->lower()->squish()->toString();
        $t = $norm($titulo);
        foreach (self::COLUMNAS as $k => [$nombre]) {
            if ($t === $norm($nombre) || $t === $k) {
                return $k;
            }
        }

        return null;
    }

    private function piezas(array $d, ?TipoEmbalaje $embalaje, int $cantidad): array
    {
        $n = fn (string $k) => trim((string) ($d[$k] ?? '')) === '' ? null : (float) str_replace(',', '.', (string) $d[$k]);
        $sinMedidas = $embalaje && ! $embalaje->requiere_dimensiones;
        $pieza = array_filter([
            'tipo_embalaje' => $embalaje?->codigo, 'peso_kg' => $n('peso_kg'),
            'largo_cm' => $sinMedidas ? null : $n('largo_cm'), 'ancho_cm' => $sinMedidas ? null : $n('ancho_cm'), 'alto_cm' => $sinMedidas ? null : $n('alto_cm'),
            'descripcion' => trim(($d['contenido'] ?? '').(! empty($d['pedido']) ? " · Pedido {$d['pedido']}" : ''), ' ·') ?: null,
        ], fn ($x) => $x !== null);

        return array_fill(0, max(1, min($cantidad, CreateGuiaAction::MAX_PIEZAS)), $pieza);
    }

    /** Catálogos para validar las filas de una carga (una sola vez). */
    private function contexto(CargaMasiva $carga): array
    {
        if ($this->ctx && $this->ctx['carga'] === $carga->id) {
            return $this->ctx;
        }
        $cliente = $carga->cliente;
        $ciudades = Ciudad::where('activo', true)->get();
        $servicios = Servicio::paraCliente($cliente)->get();
        $origen = $carga->direccion_recojo_id ? $carga->direccionRecojo : null;
        $sucursalOrigen = $carga->sucursal_origen_id ? $carga->sucursalOrigen
            : ($origen ? Branch::where('ciudad_id', $origen->ciudad_id)->where('activa', true)->orderBy('id')->first() : null);

        return $this->ctx = [
            'carga' => $carga->id,
            'cliente' => $cliente,
            'ciudades' => $ciudades->flatMap(fn ($c) => [mb_strtolower($c->nombre) => $c, mb_strtolower($c->codigo) => $c])->all(),
            'sucursales' => Branch::where('activa', true)->get()->keyBy(fn ($b) => mb_strtolower($b->abreviatura))->all(),
            'servicios' => $servicios->keyBy(fn ($s) => mb_strtolower($s->codigo))->all(),
            'servicio_defecto' => $carga->servicio_id ? $servicios->firstWhere('id', $carga->servicio_id) : null,
            'embalajes' => TipoEmbalaje::all()->keyBy('codigo')->all(),
            'ciudad_origen' => $origen?->ciudad_id ?? $sucursalOrigen?->ciudad_id,
            'sucursal_origen' => $sucursalOrigen,
            'ciudades_con_zonas' => ZonaReparto::where('zona_reparto.activa', true)->join('branches', 'branches.id', '=', 'zona_reparto.sucursal_id')
                ->pluck('branches.ciudad_id')->unique()->flip()->map(fn () => true)->all(),
        ];
    }

    /** Totales de la carga para el paso 3. */
    public function resumen(CargaMasiva $carga): array
    {
        $porEstado = $carga->filas()->selectRaw('estado, count(*) as n, coalesce(sum(total), 0) as total')->groupBy('estado')->get()->keyBy('estado');
        $n = fn (string $e) => (int) ($porEstado[$e]->n ?? 0);

        return [
            'filas' => $carga->total_filas,
            'validas' => $n('VALIDA'),
            'advertencias' => $n('ADVERTENCIA'),
            'errores' => $n('ERROR'),
            /** Lo que se va a crear: válidas + con advertencia. */
            'a_crear' => $n('VALIDA') + $n('ADVERTENCIA'),
            'total' => round((float) ($porEstado['VALIDA']->total ?? 0) + (float) ($porEstado['ADVERTENCIA']->total ?? 0), 2),
            /** Filas aseguradas: al confirmar hace falta `declaracion_seguro`. */
            'aseguradas' => $carga->filas()->whereIn('estado', ['VALIDA', 'ADVERTENCIA'])->whereRaw("coalesce(nullif(datos->>'valor_asegurado', ''), '0') <> '0'")->count(),
            /** Con pago QR: lo que falta pagar de las guías ya creadas (un solo QR para toda la carga). */
            'qr_pendiente' => $this->qrPendiente($carga),
        ];
    }

    /** Guías de la carga creadas para pagar por QR y todavía sin pagar. */
    public function guiasQrPendientes(CargaMasiva $carga): Collection
    {
        return Guia::whereIn('id', $carga->filas()->whereNotNull('guia_id')->select('guia_id'))->where('medio_pago_previsto', 'QR')
            ->whereNotExists(fn ($q) => $q->from('pago')->whereColumn('pago.guia_id', 'guia.id')->where('pago.concepto', 'FLETE')->where('pago.estado', 'CONFIRMADO'))
            ->get();
    }

    public function qrPendiente(CargaMasiva $carga): float
    {
        return ($carga->confirmacion['pago'] ?? null) === 'QR' ? round((float) $this->guiasQrPendientes($carga)->sum('importe_total'), 2) : 0.0;
    }

    /** @param  Collection<int, CargaMasivaFila>  $filas */
    public static function filasJson(Collection $filas): array
    {
        return $filas->map(fn (CargaMasivaFila $f) => [
            'id' => $f->id, 'fila' => $f->nro_fila, 'datos' => $f->datos,
            /** VALIDA (✓), ADVERTENCIA (⚠) o ERROR (✕). */
            'estado' => $f->estado,
            /** @var list<array{campo: string, tipo: string, mensaje: string}> */
            'mensajes' => $f->mensajes ?? [],
            'total' => $f->total !== null ? (float) $f->total : null,
            'guia' => $f->guia_id ? ['id' => $f->guia_id, 'numero' => $f->guia?->numero] : null,
            'error_creacion' => $f->error_creacion,
        ])->values()->all();
    }
}
