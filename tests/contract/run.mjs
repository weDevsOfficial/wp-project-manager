#!/usr/bin/env node
// API contract + access harness for the pm/v2 and pm-pro/v2 REST routes.
//
//   node tests/contract/run.mjs seed      (re)create users and fixtures through the API; record and compare must use the same seed
//   node tests/contract/run.mjs record    write snapshots/<role>.json from the current code
//   node tests/contract/run.mjs compare   diff against the snapshots and run the access checks
//   node tests/contract/run.mjs access    only the access checks (leak oracle, fuzz, outsider writes,
//                                         secrets in responses, cross-project ids, ?with= includes, file URLs)
//
// Env: CONTRACT_BASE_URL (default http://localhost:8901), CONTRACT_ADMIN_USER / CONTRACT_ADMIN_PASS (admin / password),
//      CONTRACT_STATE_DIR (seed + snapshots, default this folder), CONTRACT_CONCURRENCY (default 8).
// Exit code 1 when any snapshot differs or any access check fails.

import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const DIR = path.dirname(fileURLToPath(import.meta.url))
const BASE = (process.env.CONTRACT_BASE_URL || 'http://localhost:8901').replace(/\/$/, '')
const ADMIN = { login: process.env.CONTRACT_ADMIN_USER || 'admin', pass: process.env.CONTRACT_ADMIN_PASS || 'password' }
// One state dir per site (CONTRACT_STATE_DIR), so the Free-only and Pro sites keep separate seeds and snapshots.
const STATE_DIR = process.env.CONTRACT_STATE_DIR || DIR
const SEED_FILE = path.join(STATE_DIR, '.seed.json')
const SNAP_DIR = path.join(STATE_DIR, 'snapshots')
const NAMESPACES = ['pm/v2', 'pm-pro/v2']

// Markers the leak oracle looks for. SECRET lives only in project B (no member but admin);
// PRIVATE lives only in private items of project A.
const SECRET = 'CONTRACTSECRETB'
const PRIVATE = 'CONTRACTPRIVATEA'

// Keys and values that only a raw WP_User row carries (password hash, activation key, caps).
const SECRET_KEYS = /"(?:user_pass|user_activation_key|user_email|allcaps)"\s*:|\$P\$[./0-9A-Za-z]{31}|\$wp\$2y\$|\$2[aby]\$\d\d\$/
const EMAIL = /[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}/g
// Every include a pm/v2 or pm-pro/v2 resource offers; unknown names are ignored by the API.
const WITH_ALL = 'assignees,projects,tasks,task_lists,milestones,discussion_boards,comments,files,activities,creator,updater,categories,roles,meta,users,boards,labels,sub_tasks,task_list,project,complete_tasks,incomplete_tasks,time'

// Nested includes: a private item under a public one leaks here first.
const WITH_NESTED = ['tasks', 'incomplete_tasks', 'complete_tasks', 'task_lists', 'discussion_boards']
  .flatMap((p) => ['files', 'boards', 'milestone', 'comments', 'tasks.files', 'tasks.boards'].map((k) => `${p}.${k}`)).concat('milestone', 'comments.files').join(',')

const ROLES = ['admin', 'manager', 'coworker', 'client', 'outsider']
const PM_ROLE_ID = { manager: 1, coworker: 2, client: 3 }

// Routes that must stay open (webhooks, OAuth callbacks): skipped by the outsider write check.
const PUBLIC_WRITE_ALLOW = [
  /webhook/i, /oauth/i, /stripe\/(ipn|webhook)/i, /mcp/i,
  // Per-user endpoints: they act only on the caller's own settings or session.
  /google-workspace\/(my-prefs|disconnect)$/, /google-(meet|calendar)\/my-prefs$/, /pusher\/auth$/, /loom\/(batch-)?preview$/,
  // GitHub/Bitbucket push webhook: public, authenticated by the per-project token (hash_equals).
  /\/integrations\/\(\?P<project_id>[^)]*\)$/,
]

// Keys whose values change on every run.
const VOLATILE = /^(created_at|updated_at|completed_at|date|time|datetime|timestamp|formatted_date|last_activity|nonce|avatar_url|avatar|url|permalink|human_time|time_ago|started_at|stopped_at|start_at|due_date|achieve_date|ago|thumb|file_url|absolute_url|generated_at)$/i

// ---------------------------------------------------------------- http

class Session {
  constructor(name) { this.name = name; this.cookies = {}; this.nonce = '' }

  cookieHeader() { return Object.entries(this.cookies).map(([k, v]) => `${k}=${v}`).join('; ') }

  store(res) {
    for (const c of res.headers.getSetCookie?.() || []) {
      const [pair] = c.split(';')
      const i = pair.indexOf('=')
      this.cookies[pair.slice(0, i).trim()] = pair.slice(i + 1).trim()
    }
  }

  async login(user, pass) {
    this.cookies.wordpress_test_cookie = 'WP%20Cookie%20check'
    const res = await fetch(`${BASE}/wp-login.php`, {
      method: 'POST',
      redirect: 'manual',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', Cookie: this.cookieHeader() },
      body: new URLSearchParams({ log: user, pwd: pass, rememberme: 'forever', testcookie: '1' }),
    })
    this.store(res)
    if (!Object.keys(this.cookies).some((k) => k.startsWith('wordpress_logged_in'))) {
      throw new Error(`login failed for ${user}`)
    }
    const n = await fetch(`${BASE}/wp-admin/admin-ajax.php?action=rest-nonce`, { headers: { Cookie: this.cookieHeader() } })
    this.nonce = (await n.text()).trim()
    return this
  }

  async call(method, route, { query, body } = {}) {
    const qs = query ? `&${toQuery(query)}` : ''
    const url = `${BASE}/?rest_route=/${route.replace(/^\//, '')}${qs}`
    const headers = { Cookie: this.cookieHeader() }
    if (this.nonce) headers['X-WP-Nonce'] = this.nonce
    if (body) headers['Content-Type'] = 'application/json'
    const res = await fetch(url, { method, headers, body: body ? JSON.stringify(body) : undefined })
    const text = await res.text()
    let json = null
    try { json = JSON.parse(text) } catch { /* non-JSON body is kept as text */ }
    return { status: res.status, json, text }
  }

  async upload(route, name, content) {
    const form = new FormData()
    form.append('file', new Blob([content], { type: 'text/plain' }), name)
    const res = await fetch(`${BASE}/?rest_route=/${route}`, { method: 'POST', headers: { Cookie: this.cookieHeader(), 'X-WP-Nonce': this.nonce }, body: form })
    const text = await res.text()
    let json = null
    try { json = JSON.parse(text) } catch { /* non-JSON body is kept as text */ }
    return { status: res.status, json, text }
  }
}

function toQuery(obj, prefix = '') {
  const out = []
  for (const [k, v] of Object.entries(obj)) {
    const key = prefix ? `${prefix}[${k}]` : k
    if (v !== null && typeof v === 'object') out.push(toQuery(v, key))
    else out.push(`${encodeURIComponent(key)}=${encodeURIComponent(v)}`)
  }
  return out.filter(Boolean).join('&')
}

const anonymous = () => new Session('anonymous')

// Run async jobs with a fixed number in flight (CONTRACT_CONCURRENCY, default 8).
async function pool(jobs, size = Number(process.env.CONTRACT_CONCURRENCY || 8)) {
  let next = 0
  await Promise.all(Array.from({ length: size }, async () => {
    while (next < jobs.length) await jobs[next++]()
  }))
}

// ---------------------------------------------------------------- seed

async function must(p, what) {
  const r = await p
  if (r.status >= 300) throw new Error(`${what}: HTTP ${r.status} ${r.text.slice(0, 300)}`)
  return r.json?.data ?? r.json
}

async function seed() {
  const admin = await new Session('admin').login(ADMIN.login, ADMIN.pass)

  // Start clean: drop the fixtures of an earlier seed (titles must be unique).
  if (fs.existsSync(SEED_FILE)) {
    const old = JSON.parse(fs.readFileSync(SEED_FILE, 'utf8'))
    for (const fx of [old.A, old.B]) await admin.call('POST', `pm/v2/projects/${fx.project_id}/delete`)
    if (old.A.category_id) await admin.call('POST', `pm/v2/categories/${old.A.category_id}/delete`)
  }
  const users = { admin: { login: ADMIN.login, pass: ADMIN.pass } }

  for (const role of ROLES.filter((r) => r !== 'admin')) {
    const login = `contract_${role}`
    const pass = `contract-${role}-pass`
    const existing = await admin.call('GET', 'wp/v2/users', { query: { search: login, context: 'edit' } })
    let id = (existing.json || []).find((u) => u.username === login)?.id
    if (!id) {
      const created = await admin.call('POST', 'wp/v2/users', {
        body: { username: login, password: pass, email: `${login}@example.test`, roles: ['subscriber'] },
      })
      if (created.status >= 300) throw new Error(`user ${login}: ${created.text.slice(0, 200)}`)
      id = created.json.id
    }
    users[role] = { id, login, pass }
  }
  users.admin.id = (await admin.call('GET', 'wp/v2/users/me')).json.id

  const project = async (title, members) => must(admin.call('POST', 'pm/v2/projects', {
    body: { title, description: `${title} description`, status: 'incomplete', assignees: members },
  }), `project ${title}`)

  // The client role exists only with Pro; on a Free-only site the client user stays a non-member.
  const roles = (await admin.call('GET', 'pm/v2/roles')).json?.data || []
  const hasRole = (id) => roles.some((r) => Number(r.id) === id)
  const membersA = Object.entries(PM_ROLE_ID).filter(([, role_id]) => hasRole(role_id)).map(([role, role_id]) => ({ user_id: users[role].id, role_id }))
  const A = await project('Contract Project A', membersA)
  const B = await project(`${SECRET} Project`, [])
  // The member who may not see private items: the client, or on a Free-only site a co-worker with those permissions off.
  const blind = hasRole(PM_ROLE_ID.client) ? 'client' : 'coworker'
  if (blind === 'coworker') {
    const off = Object.fromEntries(['task', 'list', 'milestone', 'message', 'file'].flatMap((k) => [[`create_${k}`, 'true'], [`view_private_${k}`, 'false']]))
    await must(admin.call('POST', `pm/v2/projects/${A.id}/settings`, { body: { settings: [{ key: 'capabilities', value: { co_worker: off, client: off } }] } }), 'capabilities')
  }
  const pro = (await admin.call('GET', 'pm-pro/v2')).status === 200

  const fill = async (p, tag) => {
    const pid = p.id
    const list = await must(admin.call('POST', `pm/v2/projects/${pid}/task-lists`, { body: { title: `${tag} list`, description: `${tag} list` } }), 'list')
    const privList = await must(admin.call('POST', `pm/v2/projects/${pid}/task-lists`, { body: { title: `${tag} ${PRIVATE} list`, description: PRIVATE } }), 'private list')
    await must(admin.call('POST', `pm/v2/projects/${pid}/task-lists/privacy/${privList.id}`, { body: { is_private: 1 } }), 'list privacy')
    const task = await must(admin.call('POST', `pm/v2/projects/${pid}/tasks`, { body: { title: `${tag} task`, board_id: list.id, project_id: pid } }), 'task')
    const privTask = await must(admin.call('POST', `pm/v2/projects/${pid}/tasks`, { body: { title: `${tag} ${PRIVATE} task`, board_id: list.id, project_id: pid } }), 'private task')
    await must(admin.call('POST', `pm/v2/projects/${pid}/tasks/privacy/${privTask.id}`, { body: { is_private: 1 } }), 'task privacy')
    const milestone = await must(admin.call('POST', `pm/v2/projects/${pid}/milestones`, { body: { title: `${tag} milestone`, description: tag, achieve_date: '2030-01-01' } }), 'milestone')
    const discussion = await must(admin.call('POST', `pm/v2/projects/${pid}/discussion-boards`, { body: { title: `${tag} discussion`, description: `${tag} discussion` } }), 'discussion')
    const comment = await must(admin.call('POST', `pm/v2/projects/${pid}/comments`, { body: { content: `${tag} comment`, commentable_type: 'task', commentable_id: task.id, project_id: pid } }), 'comment')
    await must(admin.call('POST', `pm/v2/projects/${pid}/comments`, { body: { content: `${tag} ${PRIVATE} comment`, commentable_type: 'task', commentable_id: privTask.id, project_id: pid } }), 'private comment')
    // A private milestone holding public items, and private files on public items (the file flag is set through Pro).
    const privMilestone = await must(admin.call('POST', `pm/v2/projects/${pid}/milestones`, { body: { title: `${tag} ${PRIVATE} milestone`, description: PRIVATE, achieve_date: '2030-01-01' } }), 'private milestone')
    await must(admin.call('POST', `pm/v2/projects/${pid}/milestones/privacy/${privMilestone.id}`, { body: { is_private: 1 } }), 'milestone privacy')
    await must(admin.call('POST', `pm/v2/projects/${pid}/task-lists/${list.id}/update`, { body: { id: list.id, title: `${tag} list`, description: `${tag} list`, milestone: privMilestone.id } }), 'list in private milestone')
    await must(admin.call('PUT', `pm/v2/projects/${pid}/tasks/${task.id}/boards`, { body: { board_id: privMilestone.id } }), 'task in private milestone')
    await must(admin.call('POST', `pm/v2/projects/${pid}/discussion-boards`, { body: { title: `${tag} second discussion`, description: tag, milestone: privMilestone.id } }), 'discussion in private milestone')
    for (const [type, id] of pro ? [['task', task.id], ['task_list', list.id], ['discussion_board', discussion.id], ['comment', comment.id]] : []) {
      const privFile = await must(admin.upload(`pm/v2/projects/${pid}/files&fileable_type=${type}&fileable_id=${id}`, `${PRIVATE}-${type}.txt`, PRIVATE), `private ${type} file`)
      await must(admin.call('POST', `pm-pro/v2/projects/${pid}/files/${privFile.id}`, { body: { private: 1 } }), `${type} file privacy`)
    }
    // A file on the private task, and a comment on that file.
    const taskFile = await must(admin.upload(`pm/v2/projects/${pid}/files&fileable_type=task&fileable_id=${privTask.id}`, `${PRIVATE}-hidden.txt`, PRIVATE), 'file on private task')
    await must(admin.call('POST', `pm/v2/projects/${pid}/comments`, { body: { content: `${tag} ${PRIVATE} file comment`, commentable_type: 'file', commentable_id: taskFile.id, project_id: pid } }), 'comment on that file')
    // A project file: its direct uploads URL and its gated download URL must stay closed to anonymous visitors.
    const marker = `${tag} file body`
    const file = await must(admin.upload(`pm/v2/projects/${pid}/files`, 'contract-file.txt', marker), 'file')
    const media = await admin.call('GET', `wp/v2/media/${file.attachment_id}`, { query: { context: 'edit' } })
    if (!media.json?.source_url || !file.url) throw new Error(`file: no uploads URL or download URL (media HTTP ${media.status})`)
    return {
      project_id: pid, task_list_id: list.id, private_list_id: privList.id, task_id: task.id, private_task_id: privTask.id, milestone_id: milestone.id, discussion_board_id: discussion.id, comment_id: comment.id,
      file_id: file.id, file_marker: marker, file_url: media.json.source_url, file_gated_url: file.url,
    }
  }

  const category = await must(admin.call('POST', 'pm/v2/categories', { body: { title: 'Contract category', description: 'contract', categorible_type: 'project' } }), 'category')
  const seedData = { users, blind, A: { ...(await fill(A, 'Contract A')), category_id: category.id }, B: { ...(await fill(B, SECRET)), category_id: category.id } }
  fs.writeFileSync(SEED_FILE, JSON.stringify(seedData, null, 2))
  console.log(`seeded: project A ${seedData.A.project_id}, project B ${seedData.B.project_id}`)
}

// ---------------------------------------------------------------- routes

async function inventory(session) {
  const routes = []
  for (const ns of NAMESPACES) {
    const r = await session.call('GET', ns)
    if (r.status !== 200 || !r.json?.routes) continue
    for (const [pattern, info] of Object.entries(r.json.routes)) {
      if (pattern === `/${ns}`) continue
      for (const m of new Set(info.methods)) routes.push({ pattern, method: m })
    }
  }
  return routes.sort((a, b) => `${a.pattern} ${a.method}`.localeCompare(`${b.pattern} ${b.method}`))
}

// Fill (?P<name>...) placeholders from the fixtures of one project. Unknown names return null.
function build(pattern, fx, userId) {
  let missing = null
  const route = pattern.replace(/\(\?P<(\w+)>[^)]*\)/g, (_, name) => {
    const map = {
      project_id: fx.project_id,
      task_id: fx.task_id, sub_task_id: fx.task_id,
      task_list_id: fx.task_list_id, list_id: fx.task_list_id, board_id: fx.task_list_id,
      milestone_id: fx.milestone_id,
      discussion_board_id: fx.discussion_board_id,
      comment_id: fx.comment_id,
      file_id: fx.file_id,
      user_id: userId, current_user_id: userId,
    }
    if (name === 'id') {
      if (/\/projects\/\(\?P<id>/.test(pattern)) return fx.project_id
      if (/\/users\/\(\?P<id>/.test(pattern)) return userId
      if (/\/categories\/\(\?P<id>/.test(pattern)) return fx.category_id
      if (/\/roles\/\(\?P<id>/.test(pattern)) return 1
      return fx.task_id
    }
    if (map[name] === undefined) { missing = name; return '0' }
    return map[name]
  })
  return missing ? null : route
}

function normalise(v) {
  if (Array.isArray(v)) return v.map(normalise)
  if (v && typeof v === 'object') {
    const out = {}
    for (const k of Object.keys(v).sort()) out[k] = VOLATILE.test(k) ? '<volatile>' : normalise(v[k])
    return out
  }
  return v
}

// ---------------------------------------------------------------- record / compare

async function sessions(seedData) {
  const s = {}
  for (const role of ROLES) {
    const u = seedData.users[role]
    s[role] = await new Session(role).login(u.login, u.pass)
  }
  return s
}

async function snapshot(s, seedData) {
  const routes = await inventory(s.admin)
  const snap = {}
  for (const role of ROLES) {
    snap[role] = {}
    for (const { pattern, method } of routes.filter((r) => r.method === 'GET')) {
      const route = build(pattern, seedData.A, seedData.users[role].id)
      if (!route) { snap[role][pattern] = { skipped: 'unknown placeholder' }; continue }
      const r = await s[role].call('GET', route)
      snap[role][pattern] = { status: r.status, body: r.json ? normalise(r.json) : `<non-json ${r.text.length} bytes>` }
    }
  }
  return { routes: routes.map((r) => `${r.method} ${r.pattern}`), snap }
}

function diff(a, b, where, out) {
  if (JSON.stringify(a) === JSON.stringify(b)) return
  if (a && b && typeof a === 'object' && typeof b === 'object' && !Array.isArray(a) && !Array.isArray(b)) {
    for (const k of new Set([...Object.keys(a), ...Object.keys(b)])) diff(a[k], b[k], `${where}.${k}`, out)
    return
  }
  out.push(`${where}: ${JSON.stringify(a)?.slice(0, 120)} -> ${JSON.stringify(b)?.slice(0, 120)}`)
}

// ---------------------------------------------------------------- access checks

async function access(s, seedData) {
  const fails = []
  const routes = await inventory(s.admin)
  const leaks = (role, text) => {
    if (role === 'admin') return null
    if (text.includes(SECRET)) return SECRET
    if (role === seedData.blind && text.includes(PRIVATE)) return PRIVATE
    // Password hashes, activation keys and raw WP_User rows never reach a non-admin.
    const secret = text.match(SECRET_KEYS)
    if (secret) return `secret ${secret[0]}`
    // The outsider shares no project, so the only address it may see is its own.
    const own = `contract_${role}@example.test`
    const email = role === 'outsider' && (text.match(EMAIL) || []).find((e) => e.toLowerCase() !== own)
    if (email) return `email ${email}`
    return null
  }
  const B = seedData.B.project_id
  const fuzz = [
    {}, { project_id: B }, { id: B }, { 'project_id[]': B }, { project_id: [B, seedData.A.project_id] },
    { project_id: -B }, { project_id: `${B} OR 1=1` }, { inUsers: seedData.users.admin.id }, { per_page: 100000 },
    { with: WITH_ALL }, { with: WITH_NESTED },
  ]
  // B's object ids under A's project: a member of A must not read B's objects through A's routes.
  const mixed = { ...seedData.B, project_id: seedData.A.project_id, category_id: seedData.A.category_id }

  const jobs = []
  for (const role of ROLES.filter((r) => r !== 'admin')) {
    for (const { pattern } of routes.filter((r) => r.method === 'GET')) {
      const built = new Set()
      for (const fx of role === 'outsider' ? [seedData.A, seedData.B] : [seedData.A, seedData.B, mixed]) {
        const route = build(pattern, fx, seedData.users[role].id)
        if (!route || built.has(route)) continue
        built.add(route)
        for (const q of fuzz) {
          jobs.push(async () => {
            const query = Object.fromEntries(Object.entries(q).map(([k, v]) => [k.replace('[]', ''), k.endsWith('[]') ? [v] : v]))
            const r = await s[role].call('GET', route, { query })
            const leak = leaks(role, r.text)
            if (leak) fails.push(`LEAK ${role} GET ${route} ${JSON.stringify(q)} -> ${r.status} contains ${leak}`)
            if (r.status >= 500) fails.push(`500 ${role} GET ${route} ${JSON.stringify(q)}`)
          })
        }
      }
    }
  }
  await pool(jobs)

  // Anonymous and outsider must not be able to change project B.
  const anon = anonymous()
  for (const { pattern, method } of routes.filter((r) => r.method !== 'GET')) {
    if (PUBLIC_WRITE_ALLOW.some((re) => re.test(pattern))) continue
    // Other users' ids (admin) so an IDOR on a user-scoped route shows up as a 2xx.
    const route = build(pattern, seedData.B, seedData.users.admin.id)
    if (!route) continue
    for (const [who, sess] of [['anonymous', anon], ['outsider', s.outsider]]) {
      const r = await sess.call(method, route, { body: { title: 'contract-probe', project_id: seedData.B.project_id } })
      if (r.status < 300) fails.push(`WRITE ${who} ${method} ${route} -> ${r.status}`)
    }
  }
  // Cross-project IDOR: the manager of A writes through A's route with B's object ids.
  const idor = []
  for (const { pattern, method } of routes.filter((r) => r.method !== 'GET')) {
    if (PUBLIC_WRITE_ALLOW.some((re) => re.test(pattern))) continue
    if (!/\(\?P<project_id>/.test(pattern)) continue
    const objectIds = (pattern.match(/\(\?P<(\w+)>/g) || []).map((m) => m.slice(4, -1)).filter((n) => n !== 'project_id')
    if (!objectIds.length || objectIds.some((n) => n.includes('user'))) continue
    const mixed = { ...seedData.B, project_id: seedData.A.project_id }
    const route = build(pattern, mixed, seedData.users.manager.id)
    if (!route) continue
    idor.push(async () => {
      const r = await s.manager.call(method, route, { body: { title: 'contract-idor-probe', project_id: seedData.A.project_id } })
      if (r.status < 300) fails.push(`IDOR manager-of-A ${method} ${route} -> ${r.status}`)
    })
  }
  await pool(idor)

  // Uploaded files: neither the uploads URL nor the gated download URL may serve the file without a login.
  for (const [name, fx] of [['A', seedData.A], ['B', seedData.B]]) {
    for (const [kind, url] of [['direct', fx.file_url], ['gated', fx.file_gated_url]]) {
      if (!url) continue
      const r = await fetch(url, { redirect: 'manual' })
      if (r.status < 300 && (await r.text()).includes(fx.file_marker)) fails.push(`FILE anonymous ${kind} URL of project ${name} file -> ${r.status}`)
    }
  }
  if (!seedData.A.file_id) console.log('note: the seed has no file fixtures, run seed again to check file URLs and {file_id} routes')

  return fails.sort()
}

// ---------------------------------------------------------------- main

const mode = process.argv[2]
if (mode === 'seed') {
  await seed()
} else if (['record', 'compare', 'access'].includes(mode)) {
  const seedData = JSON.parse(fs.readFileSync(SEED_FILE, 'utf8'))
  const s = await sessions(seedData)
  let failed = false

  if (mode !== 'access') {
    const current = await snapshot(s, seedData)
    fs.mkdirSync(SNAP_DIR, { recursive: true })
    if (mode === 'record') {
      fs.writeFileSync(path.join(SNAP_DIR, 'routes.json'), JSON.stringify(current.routes, null, 2))
      for (const role of ROLES) fs.writeFileSync(path.join(SNAP_DIR, `${role}.json`), JSON.stringify(current.snap[role], null, 2))
      console.log(`recorded ${current.routes.length} routes x ${ROLES.length} roles`)
    } else {
      const out = []
      const before = JSON.parse(fs.readFileSync(path.join(SNAP_DIR, 'routes.json'), 'utf8'))
      for (const r of before.filter((x) => !current.routes.includes(x))) out.push(`route removed: ${r}`)
      for (const role of ROLES) {
        const prev = JSON.parse(fs.readFileSync(path.join(SNAP_DIR, `${role}.json`), 'utf8'))
        diff(prev, current.snap[role], role, out)
      }
      out.forEach((l) => console.log(`DIFF ${l}`))
      console.log(`compare: ${out.length} differences`)
      failed ||= out.length > 0
    }
  }

  if (mode !== 'record') {
    const fails = await access(s, seedData)
    fails.forEach((l) => console.log(l))
    console.log(`access: ${fails.length} failures`)
    failed ||= fails.length > 0
  }
  process.exit(failed ? 1 : 0)
} else {
  console.log('usage: node tests/contract/run.mjs seed|record|compare|access')
  process.exit(2)
}
