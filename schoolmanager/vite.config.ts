import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';
import path from 'node:path';

export default defineConfig({
  plugins: [vue()],
  define: {
    'process.env.NODE_ENV': JSON.stringify('production'),
  },
  build: {
    outDir: path.resolve(__dirname),
    emptyOutDir: false,
    cssCodeSplit: false,
    lib: {
      // Single IIFE entry; the teacher-only PDF renderer lives in its own
      // bundle built via vite.config.pdf.ts (js/schoolmanager-pdf.js).
      entry: path.resolve(__dirname, 'src/main.ts'),
      name: 'SchoolManager',
      formats: ['iife'],
      fileName: () => 'js/schoolmanager-main.js',
    },
    rollupOptions: {
      output: {
        assetFileNames: (assetInfo) => {
          if (assetInfo.name && assetInfo.name.endsWith('.css')) {
            return 'css/schoolmanager-main.css';
          }
          return 'assets/[name][extname]';
        },
      },
    },
  },
});
