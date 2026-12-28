import { defineConfig, loadEnv } from 'vite';
import react from '@vitejs/plugin-react';
import { readFileSync } from 'node:fs';

export default defineConfig(({ mode }) => {
  const base = process.env.APP_BASE_PATH ?? loadEnv(mode, process.cwd(), '').APP_BASE_PATH ?? '/';
  if (!/^\/(?:[A-Za-z0-9_-]+\/)*$/.test(base)) {
    throw new Error('APP_BASE_PATH must start and end with / and contain only letters, digits, underscores and hyphens in its segments.');
  }
  const transport = process.env.APP_TRANSPORT ?? loadEnv(mode, process.cwd(), '').APP_TRANSPORT ?? 'websocket';
  if (!['websocket', 'polling'].includes(transport)) {
    throw new Error('APP_TRANSPORT must be websocket or polling.');
  }
  return {
    base,
    define: { __APP_TRANSPORT__: JSON.stringify(transport) },
    plugins: [react(), {
      name: 'apache-base-path',
      generateBundle() {
        this.emitFile({ type: 'asset', fileName: '.transport', source: transport });
        this.emitFile({
          type: 'asset',
          fileName: '.htaccess',
          source: readFileSync(transport === 'polling' ? 'deploy/public/.htaccess' : 'public/.htaccess', 'utf8')
            .replace('RewriteBase /', `RewriteBase ${base}`),
        });
      },
    }],
    server: {
      proxy: {
        [`${base}api`]: 'http://localhost:8080',
        [`${base}socket`]: { target: 'ws://localhost:8081', ws: true },
      },
    },
  };
});
