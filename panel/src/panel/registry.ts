/**
 * A list the panel's core fills when it starts and the packages it loads
 * add to the same way, in the order they register: each item once, by its
 * key, so a package cannot replace what the core offers.
 */
export interface Registry<T> {
  add(item: T): void
  all(): readonly T[]
  find(key: string): T | undefined
}

/** A registry as the panel keeps it, which can go back to what it held. */
interface RevertibleRegistry<T> extends Registry<T> {
  /** Remembers what the registry holds now; calling the answer drops what was added since. */
  mark(): () => void
}

/**
 * A registry whose items are told apart by `key`; `name` says what it
 * holds, for the error a second item with the same key raises.
 */
export function createRegistry<T>(name: string, key: (item: T) => string): RevertibleRegistry<T> {
  const items: T[] = []

  return {
    add(item) {
      if (items.some((existing) => key(existing) === key(item))) {
        throw new Error(`${name} "${key(item)}" is registered twice.`)
      }

      items.push(item)
    },
    all: () => [...items],
    find: (wanted) => items.find((item) => key(item) === wanted),
    mark() {
      const count = items.length

      return () => {
        items.length = count
      }
    },
  }
}

function isRevertible(value: unknown): value is RevertibleRegistry<unknown> {
  return (
    typeof value === 'object' &&
    value !== null &&
    typeof (value as Partial<RevertibleRegistry<unknown>>).mark === 'function'
  )
}

/**
 * Remembers what each of `registries` holds now; calling the answer drops
 * what was added to any of them since. What is no list of items, such as
 * translations, keeps it.
 */
export function markRegistries(registries: object): () => void {
  const reverts = Object.values(registries)
    .filter(isRevertible)
    .map((registry) => registry.mark())

  return () => reverts.forEach((revert) => revert())
}
