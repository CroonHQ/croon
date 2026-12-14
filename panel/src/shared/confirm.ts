/**
 * Whether the text typed to confirm a grave action names the thing it acts
 * on: the same text, ignoring spaces around it. Case counts, so the person
 * reads the name rather than guessing it.
 */
export function confirmationMatches(typed: string, expected: string): boolean {
  return expected.trim() !== '' && typed.trim() === expected.trim()
}
