/** How the installation sends email. */
export type MailTransport = 'php' | 'smtp' | 'off'

/** How the connection to an SMTP server is encrypted. */
export type SmtpEncryption = 'auto' | 'tls' | 'none'

export const MAIL_TRANSPORTS: readonly MailTransport[] = ['php', 'smtp', 'off']

export const SMTP_ENCRYPTIONS: readonly SmtpEncryption[] = ['auto', 'tls', 'none']

/** The mail settings as `mail.get` shows them: never the SMTP password itself. */
export interface MailSettings {
  transport: MailTransport
  /** '' for the default sender. */
  fromAddress: string
  fromName: string
  /** The address links in emails point to; null until one is saved. */
  panelUrl: string | null
  smtpHost: string
  smtpPort: number
  smtpEncryption: SmtpEncryption
  smtpUsername: string
  smtpPasswordSet: boolean
  /** A password is saved but was encrypted by another installation. */
  smtpPasswordUnreadable: boolean
}

/** How `mail.get` and `mail.update` answer. */
export interface MailAnswer {
  mail: MailSettings
  /** The sender of what is left empty. */
  defaults: { fromAddress: string | null; fromName: string }
  /** Whether people can ask for a password reset email. */
  passwordReset: boolean
}

/** The Email screen's form: every value as typed, the password only to change it. */
export interface MailForm {
  transport: MailTransport
  fromAddress: string
  fromName: string
  panelUrl: string
  smtpHost: string
  /** As typed: a number input's model turns what it can read into a number. */
  smtpPort: string | number
  smtpEncryption: SmtpEncryption
  smtpUsername: string
  smtpPassword: string
  clearSmtpPassword: boolean
}

/** The panel's own address, from where it is open: `https://example.com/cms`. */
export function ownPanelUrl(origin: string, baseUrl: string): string {
  return `${origin}${baseUrl}`.replace(/\/+$/, '')
}

/** The form for saved settings; an installation without a panel address offers `fallbackUrl`. */
export function toForm(settings: MailSettings, fallbackUrl: string): MailForm {
  return {
    transport: settings.transport,
    fromAddress: settings.fromAddress,
    fromName: settings.fromName,
    panelUrl: settings.panelUrl ?? fallbackUrl,
    smtpHost: settings.smtpHost,
    smtpPort: String(settings.smtpPort),
    smtpEncryption: settings.smtpEncryption,
    smtpUsername: settings.smtpUsername,
    smtpPassword: '',
    clearSmtpPassword: false,
  }
}

/**
 * What `mail.update` takes from the form: a port that is not a whole
 * number goes as typed, for the server to refuse, and the password only
 * when one was typed. The SMTP server is the form's only while the form
 * shows it: with another way of sending it goes as `saved` has it, so
 * nothing typed there and then hidden is saved, or refused out of sight.
 */
export function toInput(form: MailForm, saved: MailSettings): Record<string, unknown> {
  const sender = {
    transport: form.transport,
    fromAddress: form.fromAddress.trim(),
    fromName: form.fromName.trim(),
    panelUrl: form.panelUrl.trim(),
  }

  if (form.transport !== 'smtp') {
    return {
      ...sender,
      smtpHost: saved.smtpHost,
      smtpPort: saved.smtpPort,
      smtpEncryption: saved.smtpEncryption,
      smtpUsername: saved.smtpUsername,
    }
  }

  const port = String(form.smtpPort).trim()

  return {
    ...sender,
    smtpHost: form.smtpHost.trim(),
    smtpPort: /^\d+$/.test(port) ? Number(port) : port,
    smtpEncryption: form.smtpEncryption,
    smtpUsername: form.smtpUsername.trim(),
    ...(form.smtpPassword === '' ? {} : { smtpPassword: form.smtpPassword }),
    ...(form.clearSmtpPassword ? { clearSmtpPassword: true } : {}),
  }
}

/**
 * Whether the mail form shows the error of `key` next to an input: the
 * sender inputs show unless mail is off, and the SMTP ones only for SMTP.
 * The sender is sent whatever the transport, so a hidden input can still
 * be refused.
 */
export function isMailErrorShown(key: string, transport: MailTransport): boolean {
  if (key === 'transport') return true
  if (['fromName', 'fromAddress', 'panelUrl'].includes(key)) return transport !== 'off'

  return transport === 'smtp' && key.startsWith('smtp')
}
