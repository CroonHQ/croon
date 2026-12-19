import { describe, expect, it } from 'vitest'
import { isMailErrorShown, ownPanelUrl, toForm, toInput, type MailSettings } from './mail'

const SAVED: MailSettings = {
  transport: 'smtp',
  fromAddress: '',
  fromName: 'Acme',
  panelUrl: 'https://cms.example.com',
  smtpHost: 'smtp.example.com',
  smtpPort: 465,
  smtpEncryption: 'tls',
  smtpUsername: 'web',
  smtpPasswordSet: true,
  smtpPasswordUnreadable: false,
}

describe('ownPanelUrl', () => {
  it('joins the origin and the installation folder, without a trailing slash', () => {
    expect(ownPanelUrl('https://example.com', '/cms')).toBe('https://example.com/cms')
    expect(ownPanelUrl('https://example.com', '')).toBe('https://example.com')
    expect(ownPanelUrl('http://localhost:5173', '/')).toBe('http://localhost:5173')
  })
})

describe('the Email form', () => {
  it('offers the panel’s own address while none is saved', () => {
    expect(toForm({ ...SAVED, panelUrl: null }, 'https://here.example').panelUrl).toBe(
      'https://here.example',
    )
    expect(toForm(SAVED, 'https://here.example')).toMatchObject({
      panelUrl: 'https://cms.example.com',
      smtpPort: '465',
      smtpPassword: '',
      clearSmtpPassword: false,
    })
  })

  it('sends the password only when one is typed, and the port as a number', () => {
    const form = toForm(SAVED, '')

    expect(toInput(form, SAVED)).toEqual({
      transport: 'smtp',
      fromAddress: '',
      fromName: 'Acme',
      panelUrl: 'https://cms.example.com',
      smtpHost: 'smtp.example.com',
      smtpPort: 465,
      smtpEncryption: 'tls',
      smtpUsername: 'web',
    })
    expect(toInput({ ...form, smtpPassword: ' secret ', smtpPort: 'x' }, SAVED)).toMatchObject({
      smtpPassword: ' secret ',
      smtpPort: 'x',
    })
    expect(toInput({ ...form, smtpPort: 587 }, SAVED)).toMatchObject({ smtpPort: 587 })
    expect(toInput({ ...form, clearSmtpPassword: true }, SAVED)).toMatchObject({
      clearSmtpPassword: true,
    })
  })

  it('sends the SMTP server as saved while the form does not show it', () => {
    const hidden = {
      ...toForm(SAVED, ''),
      smtpHost: 'smtp.elsewhere.example',
      smtpPort: '25',
      smtpUsername: 'other',
      smtpPassword: 'typed',
      clearSmtpPassword: true,
    }

    for (const transport of ['php', 'off'] as const) {
      expect(toInput({ ...hidden, transport }, SAVED)).toEqual({
        transport,
        fromAddress: '',
        fromName: 'Acme',
        panelUrl: 'https://cms.example.com',
        smtpHost: 'smtp.example.com',
        smtpPort: 465,
        smtpEncryption: 'tls',
        smtpUsername: 'web',
      })
    }
  })
})

describe('isMailErrorShown', () => {
  it('places an error only where its input shows for the transport', () => {
    expect(isMailErrorShown('transport', 'off')).toBe(true)
    expect(isMailErrorShown('fromAddress', 'php')).toBe(true)
    expect(isMailErrorShown('fromAddress', 'off')).toBe(false)
    expect(isMailErrorShown('smtpPort', 'smtp')).toBe(true)
    expect(isMailErrorShown('smtpPort', 'php')).toBe(false)
  })
})
