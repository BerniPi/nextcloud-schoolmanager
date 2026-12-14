import { defineConfig } from 'vite';
import path from 'node:path';

// ---------------------------------------------------------------------------
// Zweiter Build-Durchlauf nur für den Lehrkräfte-PDF-Renderer (pdfjs-dist).
// Ergebnis: js/schoolmanager-pdf.js — wird per templates/main.php nur für
// Lehrkräfte eingebunden; der Frontend-Fallback (src/utils/pdf-loader.ts)
// injiziert das Bundle bei Bedarf selbst. Kein Vue-Plugin/CSS nötig, da
// pdf-entry.ts keine .vue-Komponenten und keine Styles referenziert.
// ---------------------------------------------------------------------------
export default defineConfig({
  define: {
    'process.env.NODE_ENV': JSON.stringify('production'),
  },
  build: {
    outDir: path.resolve(__dirname),
    emptyOutDir: false,
    cssCodeSplit: false,
    lib: {
      entry: path.resolve(__dirname, 'src/pdf-entry.ts'),
      name: 'SchoolManagerPdf',
      formats: ['iife'],
      fileName: () => 'js/schoolmanager-pdf.js',
    },
  },
});