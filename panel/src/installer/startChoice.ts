/**
 * What the installation starts with, as the radio buttons of the starting
 * point step choose it: nothing, the example project, or a package. The
 * form keeps them apart (`example` and `package`); the buttons share one
 * group, so this joins them into one value and splits it back.
 */

/** The example project's value in the group: no package file can have it, as they end in `.zip`. */
export const EXAMPLE_CHOICE = 'example'

/** The group's value for a form: the example, else the package file, else nothing (null). */
export function choiceOf(example: boolean, file: string | null): string | null {
  return example ? EXAMPLE_CHOICE : file
}

/** The form's `example` and `package` for a value of the group. */
export function startOf(choice: string | null): { example: boolean; file: string | null } {
  return choice === EXAMPLE_CHOICE
    ? { example: true, file: null }
    : { example: false, file: choice }
}
