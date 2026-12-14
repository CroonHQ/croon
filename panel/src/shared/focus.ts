/** Form fields, where a dialog or a form that has just appeared starts. */
export const FIELDS = 'input:not([type="hidden"]), select, textarea, [contenteditable="true"]'

/** Whether `element` can take focus from the keyboard now. */
export function focusable(element: HTMLElement): boolean {
  return (
    element.tabIndex >= 0 && !element.matches(':disabled') && element.getClientRects().length > 0
  )
}

/** The first element in `root` matching `selector` that can take focus, leaving out `except`. */
export function firstFocusable(
  root: ParentNode,
  selector: string,
  except?: string,
): HTMLElement | undefined {
  return Array.from(root.querySelectorAll<HTMLElement>(selector)).find(
    (element) => focusable(element) && (except === undefined || !element.matches(except)),
  )
}
