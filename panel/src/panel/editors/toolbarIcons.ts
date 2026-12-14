import {
  Bold,
  Code,
  Heading2,
  Heading3,
  Heading4,
  Italic,
  Link,
  List,
  ListOrdered,
  Minus,
  Strikethrough,
  TextQuote,
} from '@lucide/vue'
import type { Component } from 'vue'
import type { ToolbarOption } from '../schema/types'

/** The icon of each formatting option, shared by the Markdown and WYSIWYG editors. */
export const TOOLBAR_ICONS: Record<ToolbarOption, Component> = {
  bold: Bold,
  italic: Italic,
  strikethrough: Strikethrough,
  code: Code,
  link: Link,
  heading2: Heading2,
  heading3: Heading3,
  heading4: Heading4,
  bulletList: List,
  numberedList: ListOrdered,
  blockquote: TextQuote,
  horizontalRule: Minus,
}
