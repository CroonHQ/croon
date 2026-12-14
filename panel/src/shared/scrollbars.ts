/** The class on `<html>` while the system draws scrollbars that take room, which `main.scss` restyles. */
export const CLASSIC_SCROLLBARS = 'has-classic-scrollbars'

/**
 * Marks `doc` when its scrollbars take room: always on Windows, and on macOS
 * when a mouse is connected or "Show scroll bars" is set to Always. Overlay
 * scrollbars (macOS with a trackpad, phones) take none and are left to the
 * system, since styling them would keep them on screen. It is measured
 * once: plugging a mouse in on macOS takes effect on the next load.
 */
export function markClassicScrollbars(doc: Document = document): void {
  const probe = doc.createElement('div')
  probe.style.cssText = 'position:absolute;top:-100px;width:100px;height:100px;overflow:scroll'
  doc.documentElement.append(probe)
  const classic = probe.offsetWidth - probe.clientWidth > 0
  probe.remove()

  doc.documentElement.classList.toggle(CLASSIC_SCROLLBARS, classic)
}
