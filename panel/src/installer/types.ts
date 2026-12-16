export type Environment = 'development' | 'staging' | 'production'

export type SchemaEditing = 'open' | 'locked'

export type DatabaseDriver = 'sqlite' | 'mysql'

export interface Requirement {
  id: string
  passed: boolean
  required: boolean
  value: string
}

export interface PrivatePath {
  path: string
  /** Text that only the real file contains. */
  marker: string
}

/** Why a package cannot start an installation, as the server names it. */
export interface PackageRefusal {
  reason: string
  details: Record<string, unknown>
}

/** A ZIP found in `storage/packages/`, with what its manifest says when it reads. */
export interface InstallPackage {
  file: string
  bytes: number
  package: {
    packageId: string
    type: 'project' | 'content' | 'complete'
    /** ISO 8601, UTC. */
    createdAt: string
    croonVersion: string
    origin: { installationId: string; name: string; environment: string }
    contains: Record<string, boolean>
    counts: Record<string, number>
    /** Whether people or secrets are sealed with the package's password. */
    sealed: boolean
    /** The Croon version the package carries to install a new server from, or null. */
    release: string | null
    requirements: { php: string; extensions: string[] }
  } | null
  /** Null when it can start an installation. */
  refusal: PackageRefusal | null
}

/** Answer of `GET /api/install`. */
export interface InstallStatus {
  requirements: Requirement[]
  privatePaths: PrivatePath[]
  environments: Environment[]
  drivers: DatabaseDriver[]
  defaults: { prefix: string }
  passwordMinLength: number
  /** How many ZIPs wait in the packages folder; what they hold needs their password. */
  packageCount: number
  /** Whether a package is being restored into this installation. */
  restoring: boolean
  /** Whether the example project can be added: a writable `media/` folder, PHP's zlib, and no schema files uploaded with the code. */
  example: boolean
  /** Why it cannot, as a code, or null when it can. */
  exampleUnavailable: 'zlib_missing' | 'media_not_writable' | 'schema_has_project' | null
  /** What `schema/` already holds, counted from its files, or null when it holds no project. */
  project: { models: number; records: number } | null
}

export interface InstallForm {
  environment: Environment
  schemaEditing: SchemaEditing
  database: {
    driver: DatabaseDriver
    host: string
    port: number
    name: string
    user: string
    password: string
    prefix: string
  }
  admin: {
    name: string
    email: string
    password: string
  }
  /** Whether to start with the example project; never together with a package. */
  example: boolean
  /** The package to start from, or null to start empty. */
  package: string | null
  /** The password the package was made with: it shows the packages and installs from one. */
  packagePassword: string
}

/** A restore, as `/api/install/restore` answers it (a `packages.import` job). */
export interface RestoreJob {
  id: string
  state: 'checking' | 'checked' | 'converting' | 'done' | 'cancelled' | 'failed'
  input: { file: string }
  progress: { processed: number; total: number }
  report: {
    stage?: string
    package?: { contains: Record<string, boolean>; origin: { name: string } }
    problems?: { path: string; problem: string }[]
    problemCount?: number
    refusal?: Record<string, unknown>
    parts?: string[]
  }
  /** Why the last batch could not go on, or why the restore failed. */
  error: string | null
}

/** Answer of `/api/install/restore`. */
export interface RestoreState {
  job: RestoreJob | null
  installed: boolean
  adminUrl: string
  /** The packages to choose from, with `GET` and after signing in. */
  packages?: InstallPackage[]
}
