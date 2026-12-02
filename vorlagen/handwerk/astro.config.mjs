import { defineConfig, passthroughImageService } from 'astro/config';
import tailwindcss from '@tailwindcss/vite';

// Feste Einstellungen der Vorlage. root, base, outDir, cacheDir und den
// Inhalt setzt build.mjs beim Aufruf über die Programm-API.
// https://astro.build/config
export default defineConfig({
  // Keine Bildoptimierung im Build (kein sharp).
  image: {
    service: passthroughImageService(),
  },
  build: {
    assets: '_astro',
  },
  devToolbar: {
    enabled: false,
  },
  vite: {
    plugins: [tailwindcss()],
  },
});
