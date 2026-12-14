import { describe, expect, it } from 'vitest'
import { bundledModulePaths } from '../../../bundled-modules'

const store = '/app/node_modules/.pnpm'

describe('the modules a build lists for the bill of materials', () => {
  it('lists the rendered modules and stylesheets from node_modules, sorted, each once', () => {
    const paths = bundledModulePaths({
      'panel.js': {
        type: 'chunk',
        modules: {
          [`${store}/vue@3.5.45/node_modules/vue/dist/vue.runtime.mjs`]: { renderedLength: 120 },
          // A stylesheet renders no code into the chunk, only into its CSS file.
          [`${store}/@fontsource-variable+inter@5.3.0/node_modules/@fontsource-variable/inter/index.css`]:
            { renderedLength: 0 },
          // Tree-shaken away: in the module graph, not in the output.
          [`${store}/@vue+devtools-kit@8.2.1/node_modules/@vue/devtools-kit/dist/index.js`]: {
            renderedLength: 0,
          },
          // A virtual module, and a part of a file picked by a query.
          [`\0${store}/sortablejs@1.15.7/node_modules/sortablejs/modular/sortable.esm.js?commonjs-proxy`]:
            { renderedLength: 40 },
          '/app/panel/src/panel/main.ts': { renderedLength: 300 },
          '\0vite/preload-helper.js': { renderedLength: 80 },
        },
      },
      'editor.js': {
        type: 'chunk',
        modules: {
          [`${store}/vue@3.5.45/node_modules/vue/dist/vue.runtime.mjs?used`]: {
            renderedLength: 10,
          },
        },
      },
      'panel.css': { type: 'asset' },
    })

    expect(paths).toEqual([
      `${store}/@fontsource-variable+inter@5.3.0/node_modules/@fontsource-variable/inter/index.css`,
      `${store}/sortablejs@1.15.7/node_modules/sortablejs/modular/sortable.esm.js`,
      `${store}/vue@3.5.45/node_modules/vue/dist/vue.runtime.mjs`,
    ])
  })
})
