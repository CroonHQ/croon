import { expect, test, type Page } from './test.ts'
import { createPerson, TEST_PASSWORD } from './installation.ts'
import { createBooks } from './setup.ts'

const EMAIL = 'marta@example.com'

/** Signs in on a sign-in screen shown in English. */
async function signIn(page: Page): Promise<void> {
  await page.goto('/admin/login')
  await page.getByLabel('Email').fill(EMAIL)
  await page.getByLabel('Password').fill(TEST_PASSWORD)
  await page.getByRole('button', { name: 'Sign in' }).click()
}

test.describe.serial('languages', () => {
  test.beforeAll(async ({ request }) => {
    // A person of their own, so the language they choose never reaches other tests.
    createPerson('Marta Puig', EMAIL, 'editor')
    await createBooks(request)
  })

  test('shows the sign-in screen in the browser’s language, with a menu to change it', async ({
    browser,
  }) => {
    for (const [locale, title, email, lang] of [
      ['ca-ES', /^Inicia la sessió a/, 'Correu electrònic', 'ca'],
      ['es-MX', /^Iniciar sesión en/, 'Correo electrónico', 'es'],
      ['fr-FR', /^Se connecter à/, 'E-mail', 'fr'],
      ['nl-NL', /^Sign in to/, 'Email', 'en'],
    ] as const) {
      const context = await browser.newContext({ locale })
      const page = await context.newPage()
      await page.goto('/admin/login')

      await expect(page.getByRole('heading', { name: title })).toBeVisible()
      await expect(page.getByLabel(email)).toBeVisible()
      await expect(page.locator('html')).toHaveAttribute('lang', lang)
      await context.close()
    }

    const context = await browser.newContext({ locale: 'ca-ES' })
    const page = await context.newPage()
    await page.goto('/admin/login')
    await page.getByLabel('Idioma').selectOption('es')
    await expect(page.getByRole('heading', { name: /^Iniciar sesión en/ })).toBeVisible()

    // The choice stays for this browser.
    await page.reload()
    await expect(page.getByRole('heading', { name: /^Iniciar sesión en/ })).toBeVisible()
    await context.close()
  })

  test('switches the panel to Catalan and Spanish from Preferences at once', async ({ page }) => {
    await signIn(page)
    await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
    await page.getByRole('button', { name: /, account menu$/ }).click()
    await page.getByRole('menuitem', { name: 'Preferences' }).click()

    await page.getByLabel('Panel language').selectOption('ca')
    await expect(page.getByRole('heading', { name: 'Preferències' })).toBeVisible()
    const sidebar = page.getByRole('navigation', { name: 'Principal' })
    await expect(sidebar.getByRole('link', { name: 'Mèdia', exact: true })).toBeVisible()
    await expect(page.locator('html')).toHaveAttribute('lang', 'ca')

    // Saved without pressing Save, on the server.
    await page.reload()
    await expect(page.getByRole('heading', { name: 'Preferències' })).toBeVisible()

    await sidebar.getByRole('link', { name: 'Books' }).click()
    await expect(page.getByRole('columnheader', { name: 'Actualitzat' })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Registre nou' })).toBeVisible()

    await page.getByRole('button', { name: /, menú del compte$/ }).click()
    await page.getByRole('menuitem', { name: 'Preferències' }).click()
    await page.getByLabel('Idioma del panell').selectOption('es')
    await expect(page.getByRole('heading', { name: 'Preferencias' })).toBeVisible()
    await expect(
      page
        .getByRole('navigation', { name: 'Principal' })
        .getByRole('link', { name: 'Medios', exact: true }),
    ).toBeVisible()

    // Signing out keeps the language on the sign-in screen.
    await page.getByRole('button', { name: /, menú de la cuenta$/ }).click()
    await page.getByRole('menuitem', { name: 'Cerrar sesión' }).click()
    await expect(page.getByRole('heading', { name: /^Iniciar sesión en/ })).toBeVisible()
  })
})
