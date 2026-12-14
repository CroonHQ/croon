import {
  ArrowRight,
  Award,
  Bell,
  BookOpen,
  Bookmark,
  Briefcase,
  Building,
  Calendar,
  Camera,
  ChevronRight,
  Circle,
  CircleHelp,
  Dot,
  ExternalLink,
  FileText,
  Flag,
  Folder,
  Globe,
  GraduationCap,
  Hash,
  Heart,
  House,
  Image,
  Inbox,
  Info,
  Layers,
  LayoutGrid,
  Lightbulb,
  Link,
  List,
  Mail,
  MapPin,
  Megaphone,
  MessageSquare,
  Minus,
  Music,
  Newspaper,
  Package,
  Rocket,
  Settings,
  ShoppingBag,
  Square,
  Star,
  Tag,
  User,
  Users,
  Video,
  Zap,
} from '@lucide/vue'
import type { Component } from 'vue'

/**
 * The icons a menu entry may show (a folder, a link, or a model or the
 * media library instead of its own), by the Lucide names the server
 * accepts (`Navigation::ICONS`), in the order the icon picker lists them.
 */
export const MENU_ICONS: Record<string, Component> = {
  folder: Folder,
  newspaper: Newspaper,
  'file-text': FileText,
  'book-open': BookOpen,
  image: Image,
  camera: Camera,
  video: Video,
  music: Music,
  'shopping-bag': ShoppingBag,
  package: Package,
  tag: Tag,
  users: Users,
  user: User,
  calendar: Calendar,
  'map-pin': MapPin,
  briefcase: Briefcase,
  building: Building,
  house: House,
  globe: Globe,
  mail: Mail,
  'message-square': MessageSquare,
  megaphone: Megaphone,
  star: Star,
  heart: Heart,
  award: Award,
  'graduation-cap': GraduationCap,
  settings: Settings,
  'layout-grid': LayoutGrid,
  link: Link,
  'external-link': ExternalLink,
  'chevron-right': ChevronRight,
  'arrow-right': ArrowRight,
  dot: Dot,
  minus: Minus,
  circle: Circle,
  square: Square,
  hash: Hash,
  list: List,
  layers: Layers,
  bookmark: Bookmark,
  inbox: Inbox,
  info: Info,
  'circle-help': CircleHelp,
  bell: Bell,
  flag: Flag,
  zap: Zap,
  rocket: Rocket,
  lightbulb: Lightbulb,
}

/** The icon a menu entry names (`icon`), if it is one of the set. */
export function ownIcon(name: string | undefined): Component | undefined {
  return name ? MENU_ICONS[name] : undefined
}

/** The icon of a folder or link: its own, or one for its kind. */
export function menuIcon(item: {
  kind: 'folder' | 'link'
  icon?: string
  url?: string
}): Component {
  const own = ownIcon(item.icon)

  if (own) return own
  if (item.kind === 'folder') return Folder

  return /^https?:\/\//i.test(item.url ?? '') ? ExternalLink : Link
}
