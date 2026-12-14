import { describe, expect, it } from 'vitest'
import {
  choosableModels,
  eventGroups,
  hostOf,
  isUnderWay,
  looksLikeBuildHook,
  modelsForEvents,
  webhookForm,
  webhookInput,
  type Delivery,
  type Webhook,
} from './webhooks'

const webhook: Webhook = {
  id: '019a8b7c-0000-7000-8000-000000000000',
  name: 'Build',
  url: 'https://api.vercel.com/…',
  events: ['record.published'],
  models: [],
  payload: 'empty',
  secret: true,
  headers: ['X-Key'],
  allowPrivateNetwork: false,
  enabled: true,
  debounceSeconds: 10,
  unreadable: [],
  createdAt: '2026-11-17 10:00:00',
  updatedAt: '2026-11-17 10:00:00',
}

describe('webhookInput', () => {
  it('creates a webhook with the publish events and its headers', () => {
    const form = webhookForm()
    form.name = ' Build '
    form.url = 'https://hooks.example.com/build '
    form.headers = [
      { name: 'X-Key ', value: 'secret' },
      { name: '', value: '' },
    ]

    expect(webhookInput(form)).toEqual({
      name: 'Build',
      url: 'https://hooks.example.com/build',
      events: [
        'record.published',
        'record.unpublished',
        'record.deleted',
        'record.rewritten',
        'record.moved',
      ],
      models: [],
      payload: 'json',
      allowPrivateNetwork: false,
      enabled: true,
      debounceSeconds: 10,
      headers: [{ name: 'X-Key', value: 'secret' }],
    })
  })

  it('keeps the secret and headers it never saw unless they are replaced', () => {
    const form = webhookForm(webhook)

    expect(webhookInput(form, webhook)).not.toHaveProperty('url')
    expect(webhookInput(form, webhook)).not.toHaveProperty('secret')
    expect(webhookInput(form, webhook)).not.toHaveProperty('headers')
    expect(webhookInput(form, webhook)).toMatchObject({ id: webhook.id, payload: 'empty' })

    form.removeSecret = true
    form.replaceHeaders = true

    expect(webhookInput(form, webhook)).toMatchObject({ secret: null, headers: [] })

    form.secret = 'a-new-long-signing-secret'
    form.url = ' https://api.vercel.com/v1/integrations/deploy/prj/new '

    expect(webhookInput(form, webhook)).toMatchObject({
      secret: 'a-new-long-signing-secret',
      url: 'https://api.vercel.com/v1/integrations/deploy/prj/new',
    })
  })
})

describe('hostOf', () => {
  it('names the host, or keeps text that is not a URL', () => {
    expect(hostOf('https://hooks.example.com:8443/build?x=1')).toBe('hooks.example.com:8443')
    expect(hostOf('not a url')).toBe('not a url')
  })
})

describe('isUnderWay', () => {
  it('tells waiting and sending deliveries from finished ones', () => {
    const delivery = { status: 'pending' } as Delivery

    expect(isUnderWay(delivery)).toBe(true)
    expect(isUnderWay({ ...delivery, status: 'sending' })).toBe(true)
    expect(isUnderWay({ ...delivery, status: 'failed' })).toBe(false)
  })
})

describe('eventGroups', () => {
  it('puts what builds report in a group of its own', () => {
    expect(
      eventGroups(['record.published', 'schema.changed', 'deploy.started', 'deploy.failed']),
    ).toEqual([
      { key: 'content', events: ['record.published', 'schema.changed'] },
      { key: 'deploys', events: ['deploy.started', 'deploy.failed'] },
    ])
    expect(eventGroups(['record.published'])).toEqual([
      { key: 'content', events: ['record.published'] },
    ])
  })
})

describe('looksLikeBuildHook', () => {
  it('spots enabled webhooks with an empty body and no custom headers', () => {
    expect(looksLikeBuildHook({ ...webhook, headers: [] })).toBe(true)
    expect(looksLikeBuildHook(webhook)).toBe(false)
    expect(looksLikeBuildHook({ ...webhook, headers: [], payload: 'json' })).toBe(false)
    expect(looksLikeBuildHook({ ...webhook, headers: [], enabled: false })).toBe(false)
    expect(looksLikeBuildHook({ ...webhook, headers: [], unreadable: ['url'] })).toBe(false)
  })
})

describe('forms in a webhook', () => {
  it('are offered only while the webhook calls on Record created', () => {
    expect(choosableModels(['record.published'], ['m_news'], ['m_contact'])).toEqual(['m_news'])
    expect(choosableModels(['record.created'], ['m_news'], ['m_contact'])).toEqual([
      'm_news',
      'm_contact',
    ])
  })

  it('drop out when Record created is unticked, leaving the other models', () => {
    const models = ['m_news', 'm_contact']

    expect(modelsForEvents(models, ['record.published'], ['m_contact'])).toEqual(['m_news'])
    expect(modelsForEvents(models, ['record.created'], ['m_contact'])).toEqual(models)
  })
})
