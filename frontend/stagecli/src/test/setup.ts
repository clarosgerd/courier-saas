import * as matchers from '@testing-library/jest-dom/matchers';
// Solo los tipos (`expect(...).toBeInTheDocument()` en TypeScript).
import type {} from '@testing-library/jest-dom/vitest';

// Los matchers de jest-dom van al `expect` global (el que usan las pruebas con `globals: true`). Importar
// '@testing-library/jest-dom/vitest' extiende el de su propio import de 'vitest', y en Windows, según cómo
// venga escrita la ruta (c:\ o C:\), vitest puede cargarse dos veces: "Invalid Chai property: toBeInTheDocument".
expect.extend(matchers);
import { afterEach } from 'vitest';
import { cleanup } from '@testing-library/react';

afterEach(() => {
  cleanup();
  localStorage.clear();
});
