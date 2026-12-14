import { fileURLToPath, URL } from 'node:url'
import vue from '@vitejs/plugin-vue'
import vuetify from 'vite-plugin-vuetify'
import { defineConfig } from 'vitest/config'
import { isMediaCustomElement } from './build/vue-custom-elements.ts'

export default defineConfig({
  plugins: [
    vue({
      template: { compilerOptions: { isCustomElement: isMediaCustomElement } },
    }),
    vuetify({ autoImport: true }),
  ],
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('src', import.meta.url)),
    },
  },
  test: {
    testTimeout: 15_000,
    environment: 'jsdom',
    setupFiles: ['src/test/setup.ts'],
    include: ['src/**/*.test.ts', 'parity/**/*.test.ts', 'build/**/*.test.ts', 'scripts/**/*.test.ts'],
    // `npm run test:coverage`: the line coverage of the paid API page and the pieces it shares with Settings, API, and of the Connect
    // AI token pieces that name a token by its Engine and its id.
    coverage: {
      provider: 'v8',
      include: [
        'src/views/account/api-access/**',
        'src/entities/user-api/**',
        'src/views/account/settings/api/api-backend.ts',
        'src/views/account/settings/api/api-activity.ts',
        'src/entities/api-access/token-api.ts',
        'src/entities/api-access/connect-ai-access.ts',
        'src/views/account/settings/api/ApiActivity.vue',
        'src/views/account/settings/api/ApiTokenActions.vue',
        'src/views/account/settings/api/ApiTokenConfirmModal.vue',
        'src/entities/api-access/ui/ApiTokenModal.vue',
        'src/views/account/settings/api/ApiTokenTab.vue',
        'src/entities/api-access/api-access.api.ts',
        'src/entities/mcp/mcp.api.ts',
        'src/entities/mcp/mcp-tokens.ts',
        'src/entities/mcp/ui/McpTokenDeleteModal.vue',
        'src/entities/mcp/ui/McpTokenRevokeModal.vue',
        'src/entities/mcp/ui/McpTokensSection.vue',
        'src/views/connect-ai/McpActivityLog.vue',
      ],
      exclude: ['**/*.test.ts', '**/*.fixtures.ts'],
      reporter: ['text'],
    },
    server: {
      deps: {
        inline: ['vuetify'],
      },
    },
  },
  ssr: {
    noExternal: ['vuetify'],
  },
})
