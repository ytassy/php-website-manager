import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.dirname(fileURLToPath(import.meta.url));
const frontend = path.resolve(root, 'resources/frontend');
// Port hôte exposé par Docker (VITE_PORT dans docker/dev/.env).
const vitePort = Number.parseInt(process.env.VITE_PORT || '9001', 10);

export default defineConfig(({ command }) => ({
  // En build, les imports relatifs permettent l'installation dans un sous-dossier.
  // En dev, Vite sert ses modules depuis son origine dédiée.
  base: command === 'build' ? './' : '/',
  root: frontend,
  plugins: [vue()],
  resolve: {
    alias: {
      '@': path.resolve(frontend, 'src'),
    },
  },
  build: {
    outDir: path.resolve(root, 'public/assets'),
    emptyOutDir: true,
    manifest: true,
    minify: true,
    rollupOptions: {
      input: path.resolve(frontend, 'src/main.js'),
      output: {
        entryFileNames: 'js/[name].js',
        chunkFileNames: 'js/[name]-[hash].js',
        assetFileNames: (assetInfo) => {
          const name = assetInfo.name ?? '';
          if (name.endsWith('.css')) {
            return 'css/[name]-[hash][extname]';
          }
          return 'media/[name]-[hash][extname]';
        },
      },
    },
  },
  css: {
    preprocessorOptions: {
      scss: {
        quietDeps: true,
        silenceDeprecations: ['import', 'color-functions', 'global-builtin', 'mixed-decls'],
      },
    },
  },
  server: {
    host: '0.0.0.0',
    port: vitePort,
    strictPort: true,
    origin: `http://localhost:${vitePort}`,
    cors: true,
    fs: {
      strict: true,
      allow: [frontend],
      deny: ['**/.env', '**/*.php', '**/config/**', '**/var/**', '**/.git/**'],
    },
  },
}));
