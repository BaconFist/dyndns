#!/usr/bin/env node
/**
 * Dump license/homepage metadata from node_modules for the PHP licenses API.
 * package-lock.json does not reliably include description/homepage.
 */
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const frontendRoot = dirname(fileURLToPath(new URL('../package.json', import.meta.url)))
const pkg = JSON.parse(readFileSync(join(frontendRoot, 'package.json'), 'utf8'))
const deps = { ...(pkg.dependencies ?? {}), ...(pkg.devDependencies ?? {}) }

function licenseOf(meta) {
  const value = meta.license ?? meta.licenses
  if (typeof value === 'string') {
    return value
  }
  if (Array.isArray(value)) {
    return value
      .map((item) => (typeof item === 'string' ? item : item?.type ?? ''))
      .filter(Boolean)
      .join(', ')
  }
  if (value && typeof value === 'object') {
    return String(value.type ?? '')
  }
  return ''
}

function projectUrlOf(meta, name) {
  const candidates = [
    meta.homepage,
    typeof meta.repository === 'string' ? meta.repository : meta.repository?.url,
    meta.bugs?.url,
  ]
  for (const raw of candidates) {
    const url = normalizeUrl(String(raw ?? ''))
    if (url) {
      return url
    }
  }
  return `https://www.npmjs.com/package/${name}`
}

function normalizeUrl(url) {
  let value = url.trim()
  if (value === '') {
    return ''
  }
  value = value.replace(/^git\+/, '')
  const sshHost = value.match(/^git@([^:]+):(.+)$/)
  if (sshHost) {
    value = `https://${sshHost[1]}/${sshHost[2]}`
  }
  value = value.replace(/^ssh:\/\/git@/, 'https://')
  value = value.replace(/^git:\/\//, 'https://')
  value = value.replace(/\.git$/i, '')
  if (!/^https?:\/\//i.test(value)) {
    return ''
  }
  return value
}

const packages = Object.keys(deps)
  .sort()
  .map((name) => {
    const pkgPath = join(frontendRoot, 'node_modules', ...name.split('/'), 'package.json')
    const meta = existsSync(pkgPath) ? JSON.parse(readFileSync(pkgPath, 'utf8')) : {}
    return {
      name,
      version: String(meta.version ?? deps[name] ?? ''),
      license: licenseOf(meta),
      description: String(meta.description ?? ''),
      homepage: normalizeUrl(String(meta.homepage ?? '')),
      project_url: projectUrlOf(meta, name),
      source: 'npm',
    }
  })

const outFile = join(frontendRoot, 'npm-licenses.json')
writeFileSync(outFile, JSON.stringify(packages, null, 2) + '\n')
const shipped = join(frontendRoot, '..', 'resources', 'licenses')
mkdirSync(shipped, { recursive: true })
writeFileSync(join(shipped, 'npm.json'), JSON.stringify(packages, null, 2) + '\n')
console.log(`Wrote ${packages.length} npm license entries`)
