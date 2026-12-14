import { croonModule } from '@croonhq/extension-kit'

// Builds `panel-src/main.ts` into `panel/main.js`, the file the extension
// names with `addPanelModule()`.
export default croonModule({ entry: 'panel-src/main.ts', outDir: 'panel' })
