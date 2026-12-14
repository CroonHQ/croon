// @ts-check
import js from '@eslint/js'
import prettier from 'eslint-config-prettier'
import vue from 'eslint-plugin-vue'
import { defineConfig, globalIgnores } from 'eslint/config'
import globals from 'globals'
import tseslint from 'typescript-eslint'

export default defineConfig(
  globalIgnores([
    'assets/',
    'dist/',
    'vendor/',
    'storage/',
    'pro/',
    'playwright-report/',
    'test-results/',
  ]),
  js.configs.recommended,
  tseslint.configs.strict,
  vue.configs['flat/recommended'],
  {
    files: ['**/*.vue'],
    languageOptions: { parserOptions: { parser: tseslint.parser } },
  },
  {
    // The panel, and the example extensions' panel code, held to the same rules.
    files: ['panel/**/*.{ts,vue}', 'kit/examples/*/panel-src/**/*.{ts,vue}'],
    languageOptions: { globals: globals.browser },
    rules: {
      'vue/block-lang': ['error', { script: { lang: 'ts' } }],
      'vue/component-api-style': ['error', ['script-setup']],
      'vue/define-props-declaration': ['error', 'type-based'],
      'vue/define-emits-declaration': ['error', 'type-based'],
      // Interface text comes from the locale files, never from templates. The
      // brand and its "C" mark, and punctuation, are the same in every language.
      'vue/no-bare-strings-in-template': [
        'error',
        { allowlist: ['Croon', 'C', '(', ')', ',', '.', ':', '·', '•', '–', '*'] },
      ],
    },
  },
  {
    files: ['*.{js,ts}', 'kit/*.ts', 'kit/src/**/*.ts', 'tests/e2e/**/*.ts'],
    languageOptions: { globals: globals.node },
  },
  prettier,
)
