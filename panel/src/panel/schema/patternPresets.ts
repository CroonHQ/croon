/**
 * Common patterns a developer can start from in the field dialog. The regex
 * follows the server's rules (PCRE in Unicode mode, no delimiters) and also
 * works as a JavaScript `RegExp` with the `u` flag. Names and descriptions
 * come from `panel.validations.presets.<key>`.
 */
export const PATTERN_PRESETS = [
  { key: 'lettersDigits', regex: '^[A-Za-z0-9]+$' },
  { key: 'slug', regex: '^[a-z0-9]+(?:-[a-z0-9]+)*$' },
  { key: 'digits', regex: '^[0-9]+$' },
  { key: 'noSpaces', regex: '^\\S+$' },
] as const

export type PatternPresetKey = (typeof PATTERN_PRESETS)[number]['key']
