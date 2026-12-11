import { useState, type FormEvent } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { api, datos, enviarFormulario, ErrorApi } from '@/api/cliente';
import { useCatalogos } from '@/api/catalogos';
import { ElegirArchivos } from '@/ui/Archivos';
import { useGuardar } from '@comun/api/mutacion';
import { useAviso } from '@comun/ui/aviso';
import { Aviso, Boton, Campo, Cargando, Icono, Vacio } from '@comun/ui/basicos';
import { Grilla, Selector } from '@comun/ui/campos';
import { diaCorto } from '@comun/ui/formato';
import { Modal } from '@comun/ui/Modal';
import { Insignia } from '@comun/ui/Tabla';
import { usd, type Prealerta } from './tipos';

const TRANSPORTISTAS = ['Amazon', 'UPS', 'USPS', 'FedEx', 'DHL', 'Otro'];

/** Las compras que van a llegar a Miami: avisar con el tracking para que el paquete se identifique solo. */
export function Prealertas() {
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ['casillero', 'prealertas'], queryFn: async () => (await datos(api.GET('/cli/casillero/prealertas'))).data as unknown as Prealerta[] });
  const [editando, setEditando] = useState<Prealerta | 'nueva' | null>(null);
  const [anulando, setAnulando] = useState<Prealerta | null>(null);
  const anular = useGuardar(async (p: Prealerta) => datos(api.DELETE('/cli/casillero/prealertas/{prealerta}', { params: { path: { prealerta: p.id } } })), {
    invalidar: [['casillero']],
    exito: 'Anulamos la prealerta',
    alTerminar: () => setAnulando(null),
  });

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-sm text-tenue">Avísanos de cada compra antes de que llegue a Miami.</p>
        <Boton icono="add" onClick={() => setEditando('nueva')}>
          Nueva prealerta
        </Boton>
      </div>
      {q.isPending ? (
        <Cargando />
      ) : q.isError ? (
        <Aviso>{q.error.message}</Aviso>
      ) : q.data.length === 0 ? (
        <Vacio icono="notification_add" texto="Todavía no cargaste prealertas." />
      ) : (
        <ul className="divide-y divide-borde" aria-label="Prealertas">
          {q.data.map((p) => (
            <li key={p.id} className="flex flex-wrap items-center gap-3 py-3 text-sm">
              <span className="min-w-0 flex-1">
                <b className="block truncate">
                  {p.tienda} · {p.contenido}
                </b>
                <small className="text-tenue">
                  {[p.transportista_ext, p.tracking].filter(Boolean).join(' ')} · {usd(p.valor_usd)} · {diaCorto(p.creada_en)}
                  {p.tiene_factura && (
                    <>
                      {' '}
                      · <Icono nombre="attach_file" className="align-middle text-sm" /> factura
                    </>
                  )}
                </small>
              </span>
              {p.estado === 'PENDIENTE' ? (
                <>
                  <Insignia tono="amarillo">Esperando el paquete</Insignia>
                  <Boton variante="secundario" icono="edit" onClick={() => setEditando(p)} aria-label={`Corregir la prealerta de ${p.tienda}`}>
                    Corregir
                  </Boton>
                  <Boton variante="fantasma" icono="close" onClick={() => setAnulando(p)} aria-label={`Anular la prealerta de ${p.tienda}`}>
                    Anular
                  </Boton>
                </>
              ) : (
                <Insignia tono="verde">Llegó a Miami</Insignia>
              )}
            </li>
          ))}
        </ul>
      )}

      {editando && (
        <DialogoPrealerta
          prealerta={editando === 'nueva' ? null : editando}
          onCerrar={() => setEditando(null)}
          onGuardada={() => {
            setEditando(null);
            qc.invalidateQueries({ queryKey: ['casillero'] });
          }}
        />
      )}
      <Modal
        abierto={!!anulando}
        titulo="Anular la prealerta"
        onCerrar={() => setAnulando(null)}
        pie={
          <>
            <Boton variante="secundario" onClick={() => setAnulando(null)}>
              Volver
            </Boton>
            <Boton variante="peligro" cargando={anular.isPending} onClick={() => anulando && anular.mutate(anulando)}>
              Anular
            </Boton>
          </>
        }
      >
        <p className="text-sm">
          ¿Anular la prealerta de <b>{anulando?.tienda}</b> ({anulando?.tracking})? Si el paquete llega igual, lo identificamos por tu código de casillero.
        </p>
      </Modal>
    </div>
  );
}

function DialogoPrealerta({ prealerta: p, onCerrar, onGuardada }: { prealerta: Prealerta | null; onCerrar: () => void; onGuardada: () => void }) {
  const avisar = useAviso();
  const catalogos = useCatalogos();
  const [f, setF] = useState({
    tienda: p?.tienda ?? '',
    transportista_ext: p?.transportista_ext ?? '',
    tracking: p?.tracking ?? '',
    contenido: p?.contenido ?? '',
    valor_usd: p ? String(p.valor_usd) : '',
    categoria: p?.categoria ?? '',
  });
  const [factura, setFactura] = useState<File[]>([]);
  const [errores, setErrores] = useState<Record<string, string>>({});
  const [enviando, setEnviando] = useState(false);
  const poner = (k: keyof typeof f) => (e: { target: { value: string } }) => setF({ ...f, [k]: e.target.value });
  const categorias = (catalogos.data?.categorias ?? []).filter((c) => c.aceptada);

  const enviar = async (e: FormEvent) => {
    e.preventDefault();
    setErrores({});
    setEnviando(true);
    try {
      await enviarFormulario(p ? `/cli/casillero/prealertas/${p.id}` : '/cli/casillero/prealertas', {
        tienda: f.tienda.trim(),
        transportista_ext: f.transportista_ext || null,
        tracking: f.tracking.trim(),
        contenido: f.contenido.trim(),
        valor_usd: f.valor_usd.replace(',', '.'),
        categoria: f.categoria || null,
        factura: factura[0] ?? null,
      });
      avisar(p ? 'Prealerta corregida' : 'Prealerta cargada: te avisamos cuando llegue a Miami');
      onGuardada();
    } catch (err) {
      if (err instanceof ErrorApi && Object.keys(err.campos).length) setErrores(Object.fromEntries(Object.entries(err.campos).map(([k, v]) => [k, v[0]])));
      else avisar((err as Error).message, 'peligro');
    } finally {
      setEnviando(false);
    }
  };

  return (
    <Modal
      abierto
      titulo={p ? `Corregir la prealerta de ${p.tienda}` : 'Nueva prealerta'}
      onCerrar={onCerrar}
      ancho="max-w-2xl"
      pie={
        <>
          <Boton variante="secundario" onClick={onCerrar}>
            Cancelar
          </Boton>
          <Boton type="submit" form="form-prealerta" cargando={enviando}>
            {p ? 'Guardar' : 'Cargar prealerta'}
          </Boton>
        </>
      }
    >
      <form id="form-prealerta" onSubmit={enviar} className="space-y-4">
        <Grilla>
          <Campo etiqueta="Tienda" name="tienda" placeholder="Amazon, Nike, Best Buy…" value={f.tienda} onChange={poner('tienda')} error={errores.tienda} />
          <Selector
            etiqueta="Transportista en EE. UU."
            name="transportista_ext"
            value={f.transportista_ext}
            onChange={poner('transportista_ext')}
            vacio="No sé"
            opciones={TRANSPORTISTAS.map((t) => ({ valor: t, texto: t }))}
            error={errores.transportista_ext}
          />
          <Campo etiqueta="Tracking" name="tracking" value={f.tracking} onChange={poner('tracking')} error={errores.tracking} />
          <Campo etiqueta="Valor de la compra (USD)" name="valor_usd" inputMode="decimal" value={f.valor_usd} onChange={poner('valor_usd')} error={errores.valor_usd} />
          <Campo etiqueta="Contenido" name="contenido" placeholder="Zapatillas, 1 par" value={f.contenido} onChange={poner('contenido')} error={errores.contenido} />
          {categorias.length > 0 && (
            <Selector
              etiqueta="Categoría"
              name="categoria"
              value={f.categoria}
              onChange={poner('categoria')}
              vacio="General"
              opciones={categorias.map((c) => ({ valor: c.codigo, texto: c.etiqueta || c.descripcion }))}
              error={errores.categoria}
            />
          )}
        </Grilla>
        <ElegirArchivos
          etiqueta={p?.tiene_factura ? 'Reemplazar la factura (opcional)' : 'Factura de la compra (opcional)'}
          ayuda="PDF o foto, hasta 6 MB. Ayuda a pasar la aduana."
          aceptar=".pdf,image/jpeg,image/png"
          maximo={1}
          archivos={factura}
          onChange={setFactura}
          error={errores.factura}
        />
        {errores.prealerta && <Aviso>{errores.prealerta}</Aviso>}
      </form>
    </Modal>
  );
}
