/**
 * Where each end-to-end test worker's installation lives. The server script
 * creates it and the tests reach into it, so both compute the same folder.
 */
import { execFileSync } from 'node:child_process'
import { copyFileSync, mkdirSync, rmSync, symlinkSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, resolve } from 'node:path'

/**
 * The first test worker's port, 8100 unless `E2E_PORT` says otherwise (Croon
 * Pro's tests run beside these from 8200). Each worker takes ten ports of its
 * own from there: its installation's, then the ones its tests serve on.
 */
export const basePort = Number(process.env.E2E_PORT ?? '8100')

/**
 * The port of the installation served for the worker at `index`, from
 * `base` (Croon Pro's configuration passes its own before it can set
 * `E2E_PORT` for its workers).
 */
export function workerPort(index: number, base = basePort): number {
  return base + 10 * index
}

// The server script gets its port; a test worker works it out from its index.
export const port =
  process.env.E2E_SERVER_PORT ?? String(workerPort(Number(process.env.TEST_PARALLEL_INDEX ?? 0)))

/** Where the worker's installation is served. */
export const baseURL = `http://127.0.0.1:${port}`

// The port names a folder that the server script deletes: only digits.
if (!/^\d{1,5}$/.test(port)) {
  throw new Error(`E2E_SERVER_PORT must be a port number, not "${port}".`)
}

export const installationRoot = join(tmpdir(), `croon-e2e-${port}`)

/** Where the server script's webhook receiver listens: the next port. */
export const receiverPort = String(Number(port) + 1)

/** The password of every person the tests create, as in the PHP tests. */
export const TEST_PASSWORD = 'correct horse battery'

const repository = resolve(import.meta.dirname, '../..')

/**
 * The built panel the installations serve: the repository's `assets/`
 * unless `E2E_ASSETS` names another folder, as Croon Pro's tests do with a
 * build of their own, so that a build of the repository's panel during their
 * run (Croon's own checks beside them) never changes it under them.
 */
const assets = process.env.E2E_ASSETS ?? join(repository, 'assets')

/**
 * Lays out a fresh, not yet installed Croon at `root`, replacing whatever
 * was there: it links the repository's source and dependencies, and the
 * built panel, and has its own config.php, storage, and media, so the tests
 * never touch the developer's local installation.
 */
export function layOutInstallation(root: string): void {
  rmSync(root, { recursive: true, force: true })
  mkdirSync(root, { recursive: true })
  mkdirSync(join(root, 'storage'))
  mkdirSync(join(root, 'media'))
  copyFileSync(join(repository, 'index.php'), join(root, 'index.php'))
  copyFileSync(join(repository, 'media/.htaccess'), join(root, 'media/.htaccess'))
  copyFileSync(join(repository, 'serve.php'), join(root, 'serve.php'))

  for (const folder of ['src', 'vendor']) {
    symlinkSync(join(repository, folder), join(root, folder))
  }

  symlinkSync(assets, join(root, 'assets'))
}

/** How a worker's installation starts: installed (the default) or a fresh upload. */
export type InstallationStart = 'installed' | 'upload'

/**
 * Gives the worker a fresh installation, installed as `install.spec.ts`
 * installs it through the installer: Ada Lovelace (`ada@example.com`)
 * administers an installation whose schema is open, in production unless
 * `environment` says otherwise. From `upload`, it stays a fresh upload for
 * the tests that install it themselves. The worker's webhook receiver
 * (`server.ts`) forgets the calls it got before.
 */
export async function resetInstallation(
  start: InstallationStart,
  environment: 'production' | 'development' = 'production',
): Promise<void> {
  layOutInstallation(installationRoot)
  // The webhook receiver forgets the calls of the project before.
  await fetch(`http://127.0.0.1:${receiverPort}/requests`, { method: 'DELETE' })

  if (start === 'upload') {
    return
  }

  const response = await fetch(`${baseURL}/api/install`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      environment,
      schemaEditing: 'open',
      database: { driver: 'sqlite' },
      admin: { name: 'Ada Lovelace', email: 'ada@example.com', password: TEST_PASSWORD },
    }),
  })

  if (response.status !== 201) {
    throw new Error(`The installation failed: ${response.status} ${await response.text()}`)
  }
}

/**
 * Lets several people sign in, each with a role, as Croon Pro does, by
 * installing a Pro package that only allows a team and brings Pro's
 * operations on people and roles (`allow-team.php`): Croon Community lets
 * only its administrator sign in. Once per installation; later calls keep it.
 */
export function allowTeam(): void {
  execFileSync('php', [resolve(import.meta.dirname, 'allow-team.php'), installationRoot])
}

/**
 * Adds a person with a role to the installation directly, quicker than
 * inviting them through Croon Pro's panel, for tests that need a
 * developer, an editor, or a custom role (by its ID), and lets them sign
 * in (`allowTeam`).
 */
export function createPerson(name: string, email: string, role: string): void {
  allowTeam()
  addPerson(name, email, role)
}

/** Adds a person with a role to the installation directly, without letting them sign in. */
export function addPerson(name: string, email: string, role: string): void {
  execFileSync('php', [
    resolve(import.meta.dirname, 'create-person.php'),
    installationRoot,
    name,
    email,
    TEST_PASSWORD,
    role,
  ])
}

/**
 * Limits a custom role to some languages directly, as Croon Pro or an
 * imported package would: Community only keeps or lifts such a limit.
 */
export function limitRoleLanguages(roleId: string, locales: string[]): void {
  execFileSync('php', [
    resolve(import.meta.dirname, 'limit-role.php'),
    installationRoot,
    roleId,
    ...locales,
  ])
}
