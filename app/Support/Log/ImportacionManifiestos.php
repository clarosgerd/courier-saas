<?php

namespace App\Support\Log;

use App\Actions\CreateGuiaAction;
use App\Actions\Facturacion\FacturarCobroAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Guia;
use App\Models\Pago;
use App\Models\RangoNumeracion;
use App\Models\User;
use App\Support\Calendario\Calendario;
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

/**
 * StageLOG · LOG-20 Importación de manifiestos: transición para las sucursales que todavía hacen el
 * manifiesto en Excel o a mano.
 *
 * 1. Plantilla con las mismas columnas que usan hoy (y una hoja de códigos).
 * 2. Subir el Excel de una sucursal de origen: una fila por envío, validada con errores en lenguaje
 *    claro ("Celular del destinatario inválido", "Ciudad destino desconocida: XXX"); edición en
 *    línea de la celda y "Validar de nuevo".
 * 3. "Crear guías": las filas válidas quedan en "Recogido" en la sucursal de origen (canal
 *    IMPORTACION, o TALONARIO si traen el número de una guía de talonario de esa sucursal). El
 *    remitente se busca por carnet o NIT; si no existe, se da de alta.
 * 4. Lo que la sucursal ya cobró (columnas "Cobrado en origen" y "Medio de cobro", solo PREPAGO): un
 *    pago del flete por lo cobrado (hasta el total de la guía), facturado, en la caja de quien
 *    confirma en esa sucursal; si cobró menos, el resto queda por cobrar.
 */
class ImportacionManifiestos
{
    public const MAX_FILAS = 500;

    /** clave => [título en la plantilla, obligatoria] */
    public const COLUMNAS = [
        'numero_guia' => ['Nº guía (talonario)', false],
        'remitente_doc' => ['CI o NIT remitente', true],
        'remitente_nombre' => ['Remitente', true],
        'remitente_celular' => ['Celular remitente', false],
        'destinatario_nombre' => ['Destinatario', true],
        'destinatario_celular' => ['Celular destinatario', true],
        'destinatario_direccion' => ['Dirección', false],
        'ciudad_destino' => ['Ciudad destino', true],
        'servicio' => ['Servicio', false],
        'piezas' => ['Piezas', true],
        'peso_kg' => ['Peso total (kg)', true],
        'tipo_envio' => ['Tipo de envío', false],
        'categoria' => ['Categoría', false],
        'modalidad_pago' => ['Modalidad de pago', false],
        'cobrado_bs' => ['Cobrado en origen (Bs)', false],
        'medio_cobro' => ['Medio de cobro', false],
    ];

    public function __construct(private CreateGuiaAction $guias) {}

    /** @return string ruta absoluta del XLSX (temporal) */
    public function plantilla(): string
    {
        $ruta = Storage::disk('local')->path('importaciones/plantilla-'.Str::uuid().'.xlsx');
        @mkdir(dirname($ruta), 0775, true);
        $negrita = new Style(fontBold: true);
        $w = new Writer;
        $w->openToFile($ruta);
        $w->getCurrentSheet()->setName('Manifiesto');
        $w->addRow(Row::fromValuesWithStyle(array_map(fn ($c) => $c[0].($c[1] ? ' *' : ''), self::COLUMNAS), $negrita));
        $w->addRow(Row::fromValues(['', '4455667', 'Rosa Quispe', '72223333', 'Hugo Rojas', '76665555', 'Calle 2, Miraflores', 'LPB', 'STD', 1, 2.5, 'CAJA_TERRESTRE', 'NORMAL', 'PREPAGO', 30, 'EFECTIVO']));
        $w->addNewSheetAndMakeItCurrent()->setName('Códigos');
        $w->addRow(Row::fromValuesWithStyle(['Qué', 'Código', 'Nombre'], $negrita));
        foreach (Ciudad::whereIn('id', Branch::where('activa', true)->whereNotNull('ciudad_id')->select('ciudad_id'))->orderBy('nombre')->get() as $c) {
            $w->addRow(Row::fromValues(['Ciudad destino', $c->codigo, $c->nombre]));
        }
        foreach (DB::table('servicio')->where('activo', true)->orderBy('codigo')->get() as $s) {
            $w->addRow(Row::fromValues(['Servicio', $s->codigo, $s->nombre]));
        }
        foreach (DB::table('tipo_envio')->where('activo', true)->orderBy('codigo')->get() as $t) {
            $w->addRow(Row::fromValues(['Tipo de envío', $t->codigo, $t->descripcion]));
        }
        foreach (DB::table('categoria_contenido')->orderBy('orden')->get() as $c) {
            $w->addRow(Row::fromValues(['Categoría', $c->codigo, $c->descripcion]));
        }
        foreach (['PREPAGO' => 'Pagado en origen', 'COLLECT' => 'Paga el destinatario'] as $c => $n) {
            $w->addRow(Row::fromValues(['Modalidad de pago', $c, $n]));
        }
        foreach (['EFECTIVO' => 'Efectivo', 'QR' => 'QR (con el comprobante)'] as $c => $n) {
            $w->addRow(Row::fromValues(['Medio de cobro', $c, $n]));
        }
        $w->close();

        return $ruta;
    }

    /** Sube el archivo, crea la importación y valida cada fila. */
    public function cargar(int $sucursalId, string $ruta, string $extension, string $archivoUrl, User $u): object
    {
        $filas = $this->leer($ruta, $extension);
        if (! $filas) {
            throw ValidationException::withMessages(['archivo' => 'El archivo no tiene filas con envíos (la primera fila son los títulos).']);
        }
        if (count($filas) > self::MAX_FILAS) {
            throw ValidationException::withMessages(['archivo' => 'Una importación admite hasta '.self::MAX_FILAS.' filas: dividí el archivo.']);
        }
        $id = DB::transaction(function () use ($sucursalId, $filas, $archivoUrl, $u) {
            $id = DB::table('importacion_manifiesto')->insertGetId(['sucursal_id' => $sucursalId, 'origen' => 'EXCEL', 'archivo_url' => $archivoUrl,
                'creado_por' => $u->id, 'created_at' => now()->format('Y-m-d H:i:s')]);
            foreach ($filas as $nro => $datos) {
                DB::table('importacion_fila')->insert(['importacion_id' => $id, 'nro_fila' => $nro, 'datos' => json_encode($datos, JSON_UNESCAPED_UNICODE)]);
            }

            return $id;
        });

        return $this->validar($this->obtener($id));
    }

    /**
     * Paso 1 con foto: la lectura (LectorManifiesto) da las filas con su confianza; cada fila exige la
     * revisión de una persona ("Revisé esta fila") antes de crear la guía.
     */
    public function cargarFoto(int $sucursalId, string $contenido, string $mime, string $archivoUrl, User $u): object
    {
        $filas = app(LectorManifiesto::class)->leer($contenido, $mime);
        if (! $filas) {
            throw ValidationException::withMessages(['foto' => 'No se encontraron envíos en la foto.']);
        }
        if (count($filas) > self::MAX_FILAS) {
            throw ValidationException::withMessages(['foto' => 'Una importación admite hasta '.self::MAX_FILAS.' filas.']);
        }
        $id = DB::transaction(function () use ($sucursalId, $filas, $archivoUrl, $u) {
            $id = DB::table('importacion_manifiesto')->insertGetId(['sucursal_id' => $sucursalId, 'origen' => 'FOTO', 'archivo_url' => $archivoUrl,
                'creado_por' => $u->id, 'created_at' => now()->format('Y-m-d H:i:s')]);
            foreach (array_values($filas) as $i => $f) {
                $datos = array_fill_keys(array_keys(self::COLUMNAS), '');
                DB::table('importacion_fila')->insert(['importacion_id' => $id, 'nro_fila' => $i + 1,
                    'datos' => json_encode([...$datos, ...array_intersect_key($f['datos'], $datos)], JSON_UNESCAPED_UNICODE), 'confianza_ocr' => $f['confianza']]);
            }

            return $id;
        });

        return $this->validar($this->obtener($id));
    }

    /** "Revisé esta fila" (foto): marca o desmarca la revisión de una persona y vuelve a validar. */
    public function revisar(object $imp, int $nro, bool $revisada, User $u): object
    {
        $this->exigirEditable($imp);
        DB::table('importacion_fila')->where('importacion_id', $imp->id)->where('nro_fila', $nro)->exists()
            ?: throw ValidationException::withMessages(['fila' => "No existe la fila {$nro}."]);
        DB::table('importacion_fila')->where('importacion_id', $imp->id)->where('nro_fila', $nro)->where('estado', '<>', 'CREADA')
            ->update(['revisada_por' => $revisada ? $u->id : null]);

        return $this->validar($imp);
    }

    public function obtener(int $id): object
    {
        return DB::table('importacion_manifiesto')->find($id) ?? abort(response()->json(['message' => 'No existe esa importación.', 'codigo' => 'NO_EXISTE'], 404));
    }

    /** Edición en línea: corrige celdas de una fila y la vuelve a validar. */
    public function corregir(object $imp, int $nro, array $celdas): object
    {
        $this->exigirEditable($imp);
        $f = DB::table('importacion_fila')->where('importacion_id', $imp->id)->where('nro_fila', $nro)->first()
            ?? throw ValidationException::withMessages(['fila' => "No existe la fila {$nro}."]);
        if ($f->estado === 'CREADA') {
            throw ValidationException::withMessages(['fila' => 'Esa fila ya creó su guía.']);
        }
        $datos = [...json_decode($f->datos, true), ...collect($celdas)->only(array_keys(self::COLUMNAS))->map(fn ($v) => trim((string) $v))->all()];
        DB::table('importacion_fila')->where('importacion_id', $imp->id)->where('nro_fila', $nro)->update(['datos' => json_encode($datos, JSON_UNESCAPED_UNICODE)]);

        return $this->validar($imp);
    }

    /** "Validar de nuevo": todas las filas que no crearon guía. */
    public function validar(object $imp): object
    {
        $this->exigirEditable($imp);
        $ctx = $this->contexto($imp);
        $filas = DB::table('importacion_fila')->where('importacion_id', $imp->id)->where('estado', '<>', 'CREADA')->orderBy('nro_fila')->get();
        $numeros = $filas->map(fn ($f) => trim((string) (json_decode($f->datos, true)['numero_guia'] ?? '')))->filter()->countBy();
        foreach ($filas as $f) {
            $errores = $this->errores(json_decode($f->datos, true), $ctx, $numeros);
            if ($imp->origen === 'FOTO' && ! $f->revisada_por) {
                $errores[] = 'Fila leída de una foto: falta la revisión de una persona';
            }
            DB::table('importacion_fila')->where('importacion_id', $imp->id)->where('nro_fila', $f->nro_fila)
                ->update(['errores' => json_encode($errores, JSON_UNESCAPED_UNICODE), 'estado' => $errores ? 'ERROR' : 'VALIDA']);
        }
        $this->recontar($imp->id);

        return $this->obtener($imp->id);
    }

    /**
     * "Crear guías": las filas válidas quedan en "Recogido" en la sucursal de origen.
     *
     * @return Collection<int, Guia>
     */
    public function confirmar(object $imp, User $u): Collection
    {
        $this->exigirEditable($imp);
        $imp = $this->validar($imp);
        $filas = DB::table('importacion_fila')->where('importacion_id', $imp->id)->where('estado', 'VALIDA')->orderBy('nro_fila')->get();
        if ($filas->isEmpty()) {
            throw ValidationException::withMessages(['importacion' => 'No hay filas válidas para crear guías.']);
        }
        $ctx = $this->contexto($imp);
        $s = $ctx['sucursal'];
        $creadas = DB::transaction(function () use ($imp, $filas, $ctx, $s, $u) {
            return $filas->map(function ($f) use ($imp, $ctx, $s, $u) {
                $d = json_decode($f->datos, true);
                $ciudad = $ctx['ciudades'][Str::lower($d['ciudad_destino'])];
                $cliente = $this->remitente($d, $s, $u);
                $numero = trim((string) ($d['numero_guia'] ?? '')) !== '' ? (int) $d['numero_guia'] : null;
                $n = (int) $d['piezas'];
                $peso = round((float) str_replace(',', '.', (string) $d['peso_kg']) / $n, 2);
                $pieza = array_filter(['peso_kg' => max($peso, 0.01), 'tipo_envio' => Str::upper($d['tipo_envio'] ?? '') ?: null,
                    'categoria' => Str::upper($d['categoria'] ?? '') ?: null], fn ($x) => $x !== null);
                $g = $this->guias->handle([
                    'canal' => $numero ? 'TALONARIO' : 'IMPORTACION', 'recogida' => true, 'numero' => $numero,
                    'cliente_id' => $cliente->id, 'branch_id' => $s->id,
                    'servicio_id' => $ctx['servicios'][Str::lower($d['servicio'] ?? '') ?: '']->id ?? $ctx['servicio_defecto']?->id,
                    'sender_name' => $d['remitente_nombre'], 'sender_phone' => $d['remitente_celular'] ?? '', 'sender_address' => $s->address,
                    'recipient_name' => $d['destinatario_nombre'], 'recipient_phone' => $d['destinatario_celular'],
                    'recipient_address' => ($d['destinatario_direccion'] ?? '') ?: 'Retira en sucursal',
                    'origin_city' => Ciudad::whereKey($s->ciudad_id)->value('nombre'), 'destination_city' => $ciudad->nombre,
                    'modalidad_pago' => Str::upper($d['modalidad_pago'] ?? '') ?: 'PREPAGO',
                    'piezas' => array_fill(0, $n, $pieza),
                ]);
                DB::table('importacion_fila')->where('importacion_id', $imp->id)->where('nro_fila', $f->nro_fila)->update(['estado' => 'CREADA', 'guia_id' => $g->id]);
                $this->cobroEnOrigen($g, $d, $cliente, $s, $u, $imp->id, (int) $f->nro_fila);

                return $g;
            });
        });
        $this->recontar($imp->id);
        DB::table('importacion_manifiesto')->where('id', $imp->id)->update(['guias_creadas' => DB::raw('guias_creadas + '.$creadas->count()),
            'confirmado_por' => $u->id, 'confirmado_en' => now()->format('Y-m-d H:i:s'),
            'estado' => DB::raw("CASE WHEN filas_error = 0 THEN 'CONFIRMADO' ELSE estado END")]);

        return $creadas;
    }

    /** Lo cobrado en origen: pago del flete (hasta el total de la guía) y su factura. */
    private function cobroEnOrigen(Guia $g, array $d, Cliente $cliente, Branch $s, User $u, int $impId, int $fila): void
    {
        $cobrado = round((float) str_replace(',', '.', trim((string) ($d['cobrado_bs'] ?? '')) ?: '0'), 2);
        $importe = min($cobrado, round((float) $g->importe_total, 2));
        if ($importe <= 0) {
            return;
        }
        Pago::create(['cliente_id' => $cliente->id, 'guia_id' => $g->id, 'concepto' => 'FLETE', 'medio' => Str::upper($d['medio_cobro']), 'importe' => $importe,
            'estado' => 'CONFIRMADO', 'referencia_externa' => "Importación {$impId}, fila {$fila}", 'cobrado_por' => $u->id,
            'sucursal_id' => $s->id, 'pagado_en' => now()]);
        app(FacturarCobroAction::class)->facturar($g, $importe, null, ['cliente_id' => $cliente->id,
            'nit_ci' => $cliente->nit ?: $cliente->nro_documento, 'razon_social' => $cliente->razon_social ?: $cliente->nombre], $u, $s->id, Str::upper($d['medio_cobro']));
    }

    public function anular(object $imp): void
    {
        $this->exigirEditable($imp);
        if (DB::table('importacion_fila')->where('importacion_id', $imp->id)->where('estado', 'CREADA')->exists()) {
            throw ValidationException::withMessages(['importacion' => 'Ya se crearon guías con esta importación: anulá las guías una por una.']);
        }
        DB::table('importacion_manifiesto')->where('id', $imp->id)->update(['estado' => 'ANULADO']);
    }

    /** Historial de importaciones (por sucursal). */
    public function historial(?int $sucursalId): Collection
    {
        return DB::table('importacion_manifiesto as i')->join('branches as s', 's.id', '=', 'i.sucursal_id')
            ->leftJoin('users as c', 'c.id', '=', 'i.confirmado_por')
            ->when($sucursalId, fn ($q) => $q->where('i.sucursal_id', $sucursalId))
            ->orderByDesc('i.id')->limit(200)->get(['i.*', 's.abreviatura', 'c.name as confirmado_por_nombre'])
            ->map(fn ($i) => $this->resumen($i) + ['sucursal' => $i->abreviatura, 'confirmado_por' => $i->confirmado_por_nombre]);
    }

    public function json(object $imp): array
    {
        $filas = DB::table('importacion_fila as f')->leftJoin('guia as g', 'g.id', '=', 'f.guia_id')->where('f.importacion_id', $imp->id)->orderBy('f.nro_fila')
            ->get(['f.*', 'g.numero as guia_numero']);
        $validas = $filas->where('estado', 'VALIDA');
        $guias = $filas->pluck('guia_id')->filter();
        $cobrado = $guias->isEmpty() ? 0.0 : (float) DB::table('pago')->whereIn('guia_id', $guias)->where('concepto', 'FLETE')->where('estado', 'CONFIRMADO')
            ->where('referencia_externa', 'like', "Importación {$imp->id},%")->sum('importe');

        return $this->resumen($imp) + [
            'sucursal' => Branch::whereKey($imp->sucursal_id)->value('abreviatura'),
            /** "3 guías válidas, 2 con número de talonario". */
            'resumen' => $validas->count().' guías válidas, '.$validas->filter(fn ($f) => trim((string) (json_decode($f->datos, true)['numero_guia'] ?? '')) !== '')->count().' con número de talonario',
            /** Lo cobrado en origen que quedó registrado (en la caja de quien confirmó). */
            'cobrado_en_origen' => round($cobrado, 2),
            /** Foto: la imagen para mostrar al lado de la tabla. */
            'foto_url' => $imp->origen === 'FOTO' ? route('tenant.log.importaciones.foto', $imp->id) : null,
            'filas' => $filas->map(fn ($f) => ['nro_fila' => (int) $f->nro_fila, 'estado' => $f->estado, 'datos' => json_decode($f->datos, true),
                /** Foto: confianza de la lectura (0 a 1) y si una persona ya la revisó. */
                'confianza' => $f->confianza_ocr !== null ? (float) $f->confianza_ocr : null, 'revisada' => $f->revisada_por !== null,
                'errores' => json_decode($f->errores, true), 'guia' => $f->guia_id ? ['id' => $f->guia_id, 'numero' => (int) $f->guia_numero,
                    'etiqueta_url' => route('tenant.shipments.label', $f->guia_id)] : null])->values(),
        ];
    }

    private function resumen(object $i): array
    {
        return ['id' => $i->id, 'sucursal_id' => $i->sucursal_id, 'origen' => $i->origen, 'estado' => $i->estado,
            'filas_total' => (int) $i->filas_total, 'filas_validas' => (int) $i->filas_validas, 'filas_error' => (int) $i->filas_error,
            'guias_creadas' => (int) $i->guias_creadas, 'creada_en' => Calendario::local($i->created_at),
            'confirmada_en' => $i->confirmado_en ? Calendario::local($i->confirmado_en) : null];
    }

    /** @return list<string> errores de la fila en lenguaje claro */
    private function errores(array $d, array $ctx, Collection $numeros): array
    {
        $v = fn (string $k) => trim((string) ($d[$k] ?? ''));
        $e = [];
        foreach (self::COLUMNAS as $k => [$titulo, $obligatoria]) {
            if ($obligatoria && $v($k) === '') {
                $e[] = "Falta {$titulo}";
            }
        }
        if ($v('destinatario_celular') !== '' && ! preg_match('/^\+?[0-9]{8,12}$/', preg_replace('/[\s-]/', '', $v('destinatario_celular')))) {
            $e[] = 'Celular del destinatario inválido';
        }
        if ($v('ciudad_destino') !== '' && ! isset($ctx['ciudades'][Str::lower($v('ciudad_destino'))])) {
            $e[] = 'Ciudad destino desconocida: '.$v('ciudad_destino');
        }
        if ($v('servicio') !== '' && ! isset($ctx['servicios'][Str::lower($v('servicio'))])) {
            $e[] = 'Servicio desconocido: '.$v('servicio');
        } elseif ($v('servicio') === '' && ! $ctx['servicio_defecto']) {
            $e[] = 'Falta el servicio';
        }
        if ($v('piezas') !== '' && (! ctype_digit($v('piezas')) || (int) $v('piezas') < 1 || (int) $v('piezas') > CreateGuiaAction::MAX_PIEZAS)) {
            $e[] = 'Cantidad de piezas inválida';
        }
        if ($v('peso_kg') !== '' && (! is_numeric(str_replace(',', '.', $v('peso_kg'))) || (float) str_replace(',', '.', $v('peso_kg')) <= 0)) {
            $e[] = 'Peso inválido';
        }
        if ($v('tipo_envio') !== '' && ! in_array(Str::upper($v('tipo_envio')), $ctx['tipos_envio'], true)) {
            $e[] = 'Tipo de envío desconocido: '.$v('tipo_envio');
        }
        if ($v('categoria') !== '' && ! in_array(Str::upper($v('categoria')), $ctx['categorias'], true)) {
            $e[] = 'Categoría desconocida: '.$v('categoria');
        }
        if ($v('modalidad_pago') !== '' && ! in_array(Str::upper($v('modalidad_pago')), ['PREPAGO', 'COLLECT'], true)) {
            $e[] = 'Modalidad de pago inválida (PREPAGO o COLLECT)';
        }
        if (($cob = $v('cobrado_bs')) !== '') {
            $e = [...$e, ...array_filter([
                ! is_numeric(str_replace(',', '.', $cob)) || (float) str_replace(',', '.', $cob) < 0 ? 'Importe cobrado inválido' : null,
                Str::upper($v('modalidad_pago') ?: 'PREPAGO') !== 'PREPAGO' ? 'Solo se registra lo cobrado en origen de un envío PREPAGO' : null,
                (float) str_replace(',', '.', $cob) > 0 && ! in_array(Str::upper($v('medio_cobro')), ['EFECTIVO', 'QR'], true) ? 'Falta el medio de cobro (EFECTIVO o QR)' : null,
            ])];
        }
        if (($n = $v('numero_guia')) !== '') {
            $t = ctype_digit($n) ? RangoNumeracion::where('tipo', 'GUIA')->where('talonario', true)->where('desde', '<=', (int) $n)->where('hasta', '>=', (int) $n)->first() : null;
            $e = [...$e, ...array_filter([
                ! ctype_digit($n) ? 'Número de guía inválido' : null,
                ctype_digit($n) && ! $t ? "La guía {$n} no pertenece a ningún talonario entregado" : null,
                $t && ! $t->activo ? "El talonario de la guía {$n} está anulado" : null,
                $t && $t->sucursal_id !== null && $t->sucursal_id !== $ctx['sucursal']->id ? "La guía {$n} es del talonario de otra sucursal" : null,
                ctype_digit($n) && Guia::withTrashed()->where('numero', (int) $n)->exists() ? "La guía {$n} ya está registrada" : null,
                ($numeros[$n] ?? 0) > 1 ? "El número {$n} está repetido en el archivo" : null,
            ])];
        }

        return array_values($e);
    }

    private function remitente(array $d, Branch $s, User $u): Cliente
    {
        $doc = Str::upper(trim((string) $d['remitente_doc']));
        $c = Cliente::where(fn ($q) => $q->where('nro_documento', $doc)->orWhere('nit', $doc))->orderBy('id')->first();
        if ($c) {
            return $c;
        }
        $c = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => $d['remitente_nombre'], 'celular' => ($d['remitente_celular'] ?? '') ?: null,
            'tipo_documento_codigo' => 'CI', 'nro_documento' => $doc, 'canal_alta' => 'MOSTRADOR', 'aprobado_por' => $u->id, 'sucursal_id' => $s->id]);
        $c->update(['codigo' => $c->codigo ?? 'CLI-'.str_pad((string) $c->id, 6, '0', STR_PAD_LEFT)]);

        return $c;
    }

    private function contexto(object $imp): array
    {
        $ciudades = Ciudad::whereIn('id', Branch::where('activa', true)->whereNotNull('ciudad_id')->select('ciudad_id'))->get();
        $servicios = DB::table('servicio')->where('activo', true)->orderBy('id')->get();

        return [
            'sucursal' => Branch::findOrFail($imp->sucursal_id),
            'ciudades' => $ciudades->keyBy(fn ($c) => Str::lower($c->codigo))->union($ciudades->keyBy(fn ($c) => Str::lower($c->nombre)))->all(),
            'servicios' => $servicios->keyBy(fn ($s) => Str::lower($s->codigo))->all(),
            'servicio_defecto' => $servicios->firstWhere('codigo', 'STD') ?? $servicios->first(),
            'tipos_envio' => DB::table('tipo_envio')->where('activo', true)->pluck('codigo')->all(),
            'categorias' => DB::table('categoria_contenido')->pluck('codigo')->all(),
        ];
    }

    private function recontar(int $id): void
    {
        $c = DB::table('importacion_fila')->where('importacion_id', $id)->selectRaw("count(*) total, count(*) filter (where estado = 'VALIDA') validas, count(*) filter (where estado = 'ERROR') errores")->first();
        DB::table('importacion_manifiesto')->where('id', $id)->whereNotIn('estado', ['CONFIRMADO', 'ANULADO'])->update(['filas_total' => $c->total, 'filas_validas' => $c->validas,
            'filas_error' => $c->errores, 'estado' => $c->errores > 0 ? 'CON_ERRORES' : 'VALIDADO']);
    }

    private function exigirEditable(object $imp): void
    {
        if (in_array($imp->estado, ['CONFIRMADO', 'ANULADO'], true)) {
            throw ValidationException::withMessages(['importacion' => 'La importación ya está '.($imp->estado === 'ANULADO' ? 'anulada.' : 'confirmada.')]);
        }
    }

    /** @return array<int, array<string, string>> filas por número de fila del archivo */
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
                    if (! in_array('destinatario_nombre', $claves, true)) {
                        $reader->close();
                        throw ValidationException::withMessages(['archivo' => 'La primera fila tiene que ser la de títulos de la plantilla (falta "Destinatario").']);
                    }

                    continue;
                }
                if (! array_filter($celdas, fn ($c) => $c !== '')) {
                    continue;
                }
                $datos = array_fill_keys(array_keys(self::COLUMNAS), '');
                foreach ($claves as $i => $clave) {
                    if ($clave && isset($celdas[$i])) {
                        $datos[$clave] = $celdas[$i];
                    }
                }
                $filas[$nro] = $datos;
            }
            break;
        }
        $reader->close();

        return $filas;
    }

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
}
