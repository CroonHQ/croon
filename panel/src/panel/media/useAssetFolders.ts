import { ref } from 'vue'
import { operation } from '../../shared/api'
import type { AssetFolder } from './types'

/**
 * The media library's folders (`assetFolders.list`), in tree order, and
 * the operations that change them or file assets in them. Each change
 * reads the folders again, so their counts stay true.
 */
export function useAssetFolders() {
  const folders = ref<AssetFolder[]>([])
  const loaded = ref(false)
  const failed = ref(false)

  async function load(): Promise<void> {
    try {
      folders.value = (await operation<{ folders: AssetFolder[] }>('assetFolders.list')).folders
      failed.value = false
    } catch {
      failed.value = true
    } finally {
      loaded.value = true
    }
  }

  async function changed<T>(request: Promise<T>): Promise<T> {
    const result = await request

    await load()

    return result
  }

  async function create(name: string, parentId: string | null): Promise<AssetFolder> {
    return (
      await changed(operation<{ folder: AssetFolder }>('assetFolders.create', { name, parentId }))
    ).folder
  }

  async function rename(id: string, name: string): Promise<AssetFolder> {
    return (await changed(operation<{ folder: AssetFolder }>('assetFolders.rename', { id, name })))
      .folder
  }

  async function move(id: string, parentId: string | null): Promise<AssetFolder> {
    return (
      await changed(operation<{ folder: AssetFolder }>('assetFolders.move', { id, parentId }))
    ).folder
  }

  async function remove(id: string): Promise<{ assets: number; folders: number }> {
    return (
      await changed(
        operation<{ moved: { assets: number; folders: number } }>('assetFolders.delete', { id }),
      )
    ).moved
  }

  /**
   * Files assets in a folder, or in the root with null; answers where they
   * went: the root when the folder was deleted in the meantime.
   */
  async function moveAssets(ids: readonly string[], folder: string | null): Promise<string | null> {
    return (await changed(operation<{ folder: string | null }>('assets.move', { ids, folder })))
      .folder
  }

  return { folders, loaded, failed, load, create, rename, move, remove, moveAssets }
}
