import vue from '@vitejs/plugin-vue'
import { fileURLToPath } from 'node:url'
import { defineConfig } from 'vitest/config'
import { bundledModules } from './panel/bundled-modules.ts'

const panelRoot = fileURLToPath(new URL('./panel', import.meta.url))

export default defineConfig({
  root: panelRoot,
  // Relative asset URLs: the PHP side injects a <base> for the install folder.
  base: './',
  plugins: [vue(), bundledModules()],
  define: {
    __VUE_I18N_FULL_INSTALL__: false,
    __VUE_I18N_LEGACY_API__: false,
    __INTLIFY_PROD_DEVTOOLS__: false,
  },
  build: {
    outDir: fileURLToPath(new URL('./assets/panel', import.meta.url)),
    emptyOutDir: true,
    rolldownOptions: {
      input: {
        panel: fileURLToPath(new URL('./panel/index.html', import.meta.url)),
        install: fileURLToPath(new URL('./panel/install.html', import.meta.url)),
      },
    },
  },
  server: {
    proxy: {
      // The API refuses a request whose Origin is not its own host, so the
      // proxy keeps the panel's Host (the shorthand would rewrite it).
      '/api': { target: 'http://127.0.0.1:8000', changeOrigin: false },
    },
  },
  test: {
    environment: 'jsdom',
    setupFiles: ['src/test-setup.ts'],
    projects: [
      { extends: true, test: { name: 'panel', include: ['src/**/*.test.ts'] } },
      // The extension kit's test builds it, and its examples, from the
      // panel's sources (`kit/build.ts`): slower, so `pnpm test:kit` runs it.
      { extends: true, test: { name: 'kit', include: ['../kit/*.test.ts'] } },
    ],
  },
})
