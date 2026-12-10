import { useState } from 'react';
import { Aviso, Cargando } from '@comun/ui/basicos';
import { Selector } from '@comun/ui/campos';
import { bs } from '@comun/ui/formato';
import { Encabezado } from '@/ui/Shell';
import { Pestanas } from '@comun/ui/Tabs';
import { Admision } from './Admision';
import { useCatalogoMostrador } from './comun';
import { MiCaja, useCajaMostrador } from './MiCaja';
import { Ventanilla } from './Ventanilla';

type Seccion = 'admision' | 'ventanilla' | 'caja';
const CLAVE_SUCURSAL = 'stageadmin:mostrador-sucursal';

/** ADM-20/21 Atención en oficina: admitir envíos, entregar en ventanilla y la caja propia del mostrador. */
export function Mostrador() {
  const catalogo = useCatalogoMostrador();
  const [seccion, setSeccion] = useState<Seccion>('admision');
  const [elegida, setElegida] = useState<number | null>(() => Number(localStorage.getItem(CLAVE_SUCURSAL)) || null);
  const sucursales = catalogo.data?.sucursales ?? [];
  const sucursal = sucursales.find((s) => s.id === elegida)?.id ?? sucursales[0]?.id ?? null;
  const caja = useCajaMostrador(sucursal);

  const elegir = (id: number) => {
    setElegida(id);
    localStorage.setItem(CLAVE_SUCURSAL, String(id));
  };

  return (
    <>
      <Encabezado
        titulo="Atención en oficina"
        subtitulo="Recibir envíos del público, entregarlos en ventanilla y rendir la caja del mostrador."
        accion={
          sucursales.length > 1 ? (
            <div className="w-64">
              <Selector
                etiqueta="Sucursal donde atendés"
                opciones={sucursales.map((s) => ({ valor: s.id, texto: `${s.abreviatura ? `${s.abreviatura} · ` : ''}${s.nombre}` }))}
                value={sucursal ?? ''}
                onChange={(e) => elegir(Number(e.target.value))}
              />
            </div>
          ) : (
            sucursales[0] && <span className="text-sm text-tenue">Sucursal: {sucursales[0].nombre}</span>
          )
        }
      />
      <Pestanas
        pestanas={[
          { valor: 'admision', texto: 'Admitir envío' },
          { valor: 'ventanilla', texto: 'Entregar en ventanilla' },
          { valor: 'caja', texto: caja.data ? `Mi caja (${bs(caja.data.efectivo)})` : 'Mi caja' },
        ]}
        actual={seccion}
        onCambiar={setSeccion}
      />
      <div className="mt-4">
        {catalogo.isLoading ? (
          <Cargando />
        ) : !catalogo.data || !sucursal ? (
          <Aviso>No tenés una sucursal activa donde atender. Pedile a un administrador que te asigne una.</Aviso>
        ) : seccion === 'admision' ? (
          <Admision key={sucursal} sucursal={sucursal} catalogo={catalogo.data} />
        ) : seccion === 'ventanilla' ? (
          <Ventanilla key={sucursal} sucursal={sucursal} />
        ) : (
          <MiCaja key={sucursal} sucursal={sucursal} />
        )}
      </div>
    </>
  );
}
