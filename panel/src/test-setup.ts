import { registerCore } from './panel/core'
import { registries } from './panel/registries'

// Unit tests read the registries as the panel does once it starts.
registerCore(registries)
