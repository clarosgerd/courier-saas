import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { BrowserRouter } from 'react-router';
import { MarcaProvider } from '@comun/marca/contexto';
import { AvisosProvider } from '@comun/ui/aviso';
import { App } from './App';
import { SesionProvider } from './auth/sesion';
import './estilos.css';

const qc = new QueryClient({ defaultOptions: { queries: { staleTime: 30_000, refetchOnWindowFocus: false, retry: 1 } } });

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <QueryClientProvider client={qc}>
      <BrowserRouter basename="/cliente">
        <MarcaProvider app="StageCLI">
          <SesionProvider>
            <AvisosProvider>
              <App />
            </AvisosProvider>
          </SesionProvider>
        </MarcaProvider>
      </BrowserRouter>
    </QueryClientProvider>
  </StrictMode>,
);
