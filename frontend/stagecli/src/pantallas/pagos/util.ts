import { useState } from 'react';
import { api, datos } from '@/api/cliente';
import { useAviso } from '@comun/ui/aviso';
import { diaCorto } from '@comun/ui/formato';

/** "10 dic · 09:30" (la API da 'Y-m-d H:i' en hora de Bolivia). */
export const fechaHora = (f: string | null | undefined) => (f ? `${diaCorto(f)}${f.length > 10 ? ` · ${f.slice(11, 16)}` : ''}` : '—');

/** Abre el PDF de la factura en otra pestaña (la API da la URL; la pestaña se abre antes para que no la bloquee el navegador). */
export function useAbrirFactura() {
  const avisar = useAviso();
  const [abriendo, setAbriendo] = useState<string | null>(null);
  const abrir = async (id: string) => {
    setAbriendo(id);
    const ventana = window.open('', '_blank');
    try {
      const r = await datos(api.GET('/cli/facturas/{factura}/pdf', { params: { path: { factura: Number(id) } } }));
      const url = (r as unknown as { data: { url: string } }).data.url;
      if (ventana) ventana.location.href = url;
      else window.location.href = url;
    } catch (e) {
      ventana?.close();
      avisar((e as Error).message, 'peligro');
    } finally {
      setAbriendo(null);
    }
  };
  return { abrir, abriendo };
}
