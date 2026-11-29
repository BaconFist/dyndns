<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { api } from '../api'
import { session } from '../auth'

type Domain = { id: number; pattern: string; description: string; ipv4?: string; ipv6?: string }
type Pattern = { id: number; pattern: string; description: string; is_active: number }
type GuideRecord = { id: string; type: string; host: string; value: string; expected?: string }
type Guide = {
  pattern: string
  pattern_id: number
  zone: string
  parent_label: string
  ns_host: string
  nameserver: string
  instruction: string
  glue_needed: boolean
  glue_host?: string | null
  ns_host: string
  nameserver: string
  glue_hint?: string
  records: GuideRecord[]
}
type NsCheckDetail = {
  resolver: string
  status: string
  seen: string[]
  error?: string | null
}
type NsCheckRecord = {
  id: string
  type: string
  host: string
  value: string
  status: string
  ok: boolean
  seen: string[]
  details: NsCheckDetail[]
}

const { t } = useI18n()
const domains = ref<Domain[]>([])
const patterns = ref<Pattern[]>([])
const guides = ref<Guide[]>([])
const subdomain = ref('')
const selectedPatternId = ref<number | null>(null)
const description = ref('')
const patternInput = ref('')
const patternDescription = ref('')
const error = ref('')
const message = ref('')
const warning = ref('')
const loading = ref(false)
const detecting = ref(false)
const checkingPatternId = ref<number | null>(null)
const checkByPattern = ref<Record<number, { all_ok?: boolean; records?: NsCheckRecord[] }>>({})
const isAdmin = computed(() => session.user?.role === 'admin')

const dnsServer = reactive({
  nameserver: '',
  public_ip: '',
  public_ipv6: '',
})

function zoneFromPattern(pattern: string): string {
  return pattern.startsWith('*.') ? pattern.slice(2) : pattern
}

const selectedPattern = computed(() =>
  patterns.value.find((p) => p.id === selectedPatternId.value) ?? null,
)

const composedFqdn = computed(() => {
  const label = subdomain.value.trim().toLowerCase().replace(/\.+$/, '')
  const zone = selectedPattern.value ? zoneFromPattern(selectedPattern.value.pattern) : ''
  if (!label || !zone) return ''
  return `${label}.${zone}`
})

async function load() {
  const data = await api.get<any>('/api/domains')
  domains.value = data.domains
  patterns.value = data.allowed_patterns || []
  guides.value = data.pattern_guides || []
  if (data.dns_server) {
    // Only show values that were explicitly saved — never invent a hostname.
    dnsServer.nameserver = data.dns_server.nameserver_hostname || ''
    dnsServer.public_ip = data.dns_server.public_ip || ''
    dnsServer.public_ipv6 = data.dns_server.public_ipv6 || ''
  }
  if (
    patterns.value.length &&
    (selectedPatternId.value === null ||
      !patterns.value.some((p) => p.id === selectedPatternId.value))
  ) {
    selectedPatternId.value = patterns.value[0].id
  }
}

async function createDomain() {
  error.value = ''
  message.value = ''
  if (!composedFqdn.value) {
    error.value = t('domain.subdomain_required')
    return
  }
  loading.value = true
  try {
    await api.post('/api/domains', { name: composedFqdn.value, description: description.value })
    subdomain.value = ''
    description.value = ''
    message.value = t('domain.created')
    await load()
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  } finally {
    loading.value = false
  }
}

async function createPattern() {
  error.value = ''
  message.value = ''
  try {
    await api.post('/api/patterns', { pattern: patternInput.value, description: patternDescription.value })
    patternInput.value = ''
    patternDescription.value = ''
    message.value = t('domain.pattern_created')
    await load()
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  }
}

async function deletePattern(id: number) {
  if (!confirm(t('domain.confirm_delete_pattern'))) return
  await api.del(`/api/patterns/${id}`)
  await load()
}

async function saveDnsServer() {
  error.value = ''
  message.value = ''
  warning.value = ''
  detecting.value = true
  try {
    const data = await api.post<any>('/api/dns-server', {
      nameserver_hostname: dnsServer.nameserver,
    })
    guides.value = data.pattern_guides || []
    if (data.dns_server) {
      dnsServer.nameserver = data.dns_server.nameserver_hostname || ''
      dnsServer.public_ip = data.dns_server.public_ip || ''
      dnsServer.public_ipv6 = data.dns_server.public_ipv6 || ''
    }
    const warns = (data.warnings || []) as string[]
    if (warns.length) {
      warning.value = warns.join(' ')
    }
    message.value = t('domain.dns_server_saved')
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  } finally {
    detecting.value = false
  }
}

async function checkPattern(id: number) {
  checkingPatternId.value = id
  try {
    const data = await api.post<any>(`/api/patterns/${id}/check-dns`)
    checkByPattern.value[id] = {
      all_ok: data.all_ok,
      records: data.dns_check?.records || [],
    }
  } catch (e) {
    checkByPattern.value[id] = {
      all_ok: false,
      records: [{
        id: 'error',
        type: 'NS',
        host: '',
        value: '',
        status: 'error',
        ok: false,
        seen: [],
        details: [{
          resolver: '—',
          status: 'error',
          seen: [],
          error: e instanceof Error ? e.message : t('common.error'),
        }],
      }],
    }
  } finally {
    checkingPatternId.value = null
  }
}

function statusLabel(status: string): string {
  if (status === 'match' || status === 'ok') return t('domain.check_ok')
  return t('domain.check_failed')
}

onMounted(async () => {
  try {
    await load()
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  }
})
</script>

<template>
  <div class="space-y-4">
    <header>
      <h1 class="text-xl font-semibold tracking-tight">{{ t('domain.title') }}</h1>
      <p class="mt-0.5 max-w-2xl text-sm text-slate-600 dark:text-slate-400">{{ t('domain.lede') }}</p>
    </header>

    <p v-if="error" class="alert alert-error">{{ error }}</p>
    <p v-if="warning" class="alert alert-warn">{{ warning }}</p>
    <p v-if="message" class="alert alert-ok">{{ message }}</p>

    <template v-if="isAdmin">
      <section class="rounded-lg border border-teal-200/70 bg-teal-50/50 p-3 dark:border-teal-900 dark:bg-teal-950/30">
        <h2 class="text-sm font-semibold">{{ t('domain.dns_server') }}</h2>
        <p class="mt-1 text-sm text-slate-600 dark:text-slate-400">{{ t('domain.dns_server_help') }}</p>
        <form class="mt-2 grid gap-2 md:grid-cols-[1fr_auto] md:items-end" @submit.prevent="saveDnsServer">
          <label class="block space-y-1">
            <span class="text-sm font-medium">{{ t('domain.nameserver') }}</span>
            <input
              v-model="dnsServer.nameserver"
              required
              class="w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 font-mono dark:border-slate-700 dark:bg-slate-950"
              autocomplete="off"
              spellcheck="false"
            />
            <span class="text-xs text-slate-500">{{ t('domain.nameserver_help') }}</span>
          </label>
          <button
            class="btn btn-primary"
            :class="{ 'btn-busy': detecting }"
            type="submit"
            :disabled="detecting"
          >
            {{ detecting ? t('common.loading') : t('common.save') }}
          </button>
        </form>
        <p v-if="dnsServer.public_ip || dnsServer.public_ipv6" class="mt-2 text-xs text-slate-600 dark:text-slate-400">
          <span v-if="dnsServer.public_ip">IPv4 <span class="font-mono">{{ dnsServer.public_ip }}</span></span>
          <span v-if="dnsServer.public_ip && dnsServer.public_ipv6"> · </span>
          <span v-if="dnsServer.public_ipv6">IPv6 <span class="font-mono">{{ dnsServer.public_ipv6 }}</span></span>
          <span class="text-slate-400"> — {{ t('domain.ips_auto') }}</span>
        </p>
      </section>

      <section class="rounded-lg border border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-900">
        <h2 class="text-sm font-semibold">{{ t('domain.allowed_patterns') }}</h2>
        <p class="mt-1 text-sm text-slate-500">{{ t('domain.allowed_patterns_help') }}</p>
        <form class="mt-2 grid gap-2 md:grid-cols-2" @submit.prevent="createPattern">
          <label class="block space-y-1">
            <span class="text-sm font-medium">{{ t('domain.zone') }}</span>
            <input v-model="patternInput" required class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 font-mono dark:border-slate-700" placeholder="*.d.example.com" />
          </label>
          <label class="block space-y-1">
            <span class="text-sm font-medium">{{ t('domain.description') }}</span>
            <input v-model="patternDescription" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 dark:border-slate-700" />
          </label>
          <div class="md:col-span-2">
            <button class="btn btn-primary" type="submit">{{ t('domain.add_pattern') }}</button>
          </div>
        </form>

        <div v-if="!guides.length" class="mt-2 text-sm text-slate-500">{{ t('domain.no_patterns') }}</div>
        <div v-for="g in guides" :key="g.pattern_id" class="mt-3 space-y-3 rounded-md border border-slate-100 p-3 dark:border-slate-800">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
              <div class="font-mono font-semibold">{{ g.pattern }}</div>
              <div class="text-xs text-slate-500">{{ t('domain.zone_label') }}: <span class="font-mono">{{ g.zone }}</span></div>
            </div>
            <button class="btn btn-danger" type="button" @click="deletePattern(g.pattern_id)">{{ t('domain.delete') }}</button>
          </div>

          <p v-if="!g.nameserver" class="alert alert-warn">{{ t('domain.need_ns_admin') }}</p>
          <template v-else>
            <p class="rounded-md bg-slate-50 px-2.5 py-1.5 text-sm dark:bg-slate-950">
              {{
                g.glue_needed
                  ? t('domain.ns_instruction_with_a', {
                      parent: g.parent_label,
                      host: g.ns_host,
                      ns: g.nameserver,
                      a_host: g.glue_host || g.ns_host,
                    })
                  : t('domain.ns_instruction', {
                      parent: g.parent_label,
                      host: g.ns_host,
                      ns: g.nameserver,
                    })
              }}
            </p>
            <p class="text-xs text-slate-500">{{ t('domain.one_ns_covers') }}</p>
            <p class="text-xs text-slate-500">{{ t('domain.ns_propagation_hint') }}</p>
            <div class="overflow-x-auto">
              <table class="min-w-full text-sm">
                <thead class="text-left text-slate-500">
                  <tr>
                    <th class="py-1 pr-3">{{ t('domain.type') }}</th>
                    <th class="py-1 pr-3">{{ t('domain.host') }}</th>
                    <th class="py-1 pr-3">{{ t('domain.value') }}</th>
                    <th class="py-1 pr-3 text-xs">{{ t('domain.in_zone') }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="r in g.records" :key="r.id" class="border-t border-slate-100 dark:border-slate-800">
                    <td class="py-1 pr-3">{{ r.type }}</td>
                    <td class="py-1 pr-3 font-mono">{{ r.host }}</td>
                    <td class="py-1 pr-3 font-mono">{{ r.value }}</td>
                    <td class="py-1 pr-3 font-mono text-xs text-slate-500">{{ g.parent_label }}</td>
                  </tr>
                </tbody>
              </table>
            </div>

            <div class="space-y-2">
              <button
                class="btn btn-secondary"
                :class="{ 'btn-busy': checkingPatternId === g.pattern_id }"
                type="button"
                :disabled="checkingPatternId === g.pattern_id"
                @click="checkPattern(g.pattern_id)"
              >
                {{ checkingPatternId === g.pattern_id ? t('common.loading') : t('domain.check_dns') }}
              </button>

              <div v-if="checkByPattern[g.pattern_id]" class="rounded-md border border-slate-200 p-2 dark:border-slate-700">
                <p
                  class="alert mb-2"
                  :class="checkByPattern[g.pattern_id].all_ok ? 'alert-ok' : 'alert-warn'"
                >
                  {{ checkByPattern[g.pattern_id].all_ok ? t('domain.ns_ok') : t('domain.ns_check_done') }}
                </p>
                <div class="overflow-x-auto">
                  <table class="min-w-full text-sm">
                    <thead class="text-left text-slate-500">
                      <tr>
                        <th class="py-1.5 pr-3">{{ t('domain.check_resolver') }}</th>
                        <th class="py-1.5 pr-3">{{ t('domain.check_expected') }}</th>
                        <th class="py-1.5 pr-3">{{ t('domain.check_actual') }}</th>
                        <th class="py-1.5">{{ t('domain.check_status_col') }}</th>
                      </tr>
                    </thead>
                    <tbody>
                      <template v-for="rec in checkByPattern[g.pattern_id].records || []" :key="rec.id">
                        <tr
                          v-for="(d, i) in rec.details"
                          :key="rec.id + '-' + i"
                          class="border-t border-slate-100 dark:border-slate-800"
                        >
                          <td class="py-1.5 pr-3 font-mono text-xs">{{ d.resolver }}</td>
                          <td class="max-w-xs break-all py-1.5 pr-3 font-mono text-xs">
                            {{ rec.type }} {{ g.zone }} → {{ g.nameserver }}
                          </td>
                          <td class="max-w-xs break-all py-1.5 pr-3 font-mono text-xs">
                            {{ d.error || (d.seen?.length ? d.seen.join(', ') : '—') }}
                          </td>
                          <td class="py-1.5">
                            <span
                              class="rounded px-1.5 py-0.5 text-xs font-semibold"
                              :class="d.status === 'match'
                                ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200'
                                : 'bg-rose-100 text-rose-800 dark:bg-rose-950 dark:text-rose-200'"
                            >{{ statusLabel(d.status) }}</span>
                          </td>
                        </tr>
                      </template>
                    </tbody>
                  </table>
                </div>
              </div>
            </div>
          </template>
        </div>
      </section>
    </template>

    <section class="rounded-lg border border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-900">
      <h2 class="text-sm font-semibold">{{ t('domain.create') }}</h2>
      <p class="mt-1 text-sm text-slate-500">{{ t('domain.create_help') }}</p>
      <p v-if="!patterns.length" class="mt-2 alert alert-warn">{{ t('domain.no_patterns_user') }}</p>
      <form v-else class="mt-2 grid gap-2 md:grid-cols-3" @submit.prevent="createDomain">
        <label class="block space-y-1">
          <span class="text-sm font-medium">{{ t('domain.subdomain') }}</span>
          <input
            v-model="subdomain"
            required
            class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 font-mono dark:border-slate-700"
            placeholder="foo"
            autocomplete="off"
            spellcheck="false"
          />
        </label>
        <label class="block space-y-1">
          <span class="text-sm font-medium">{{ t('domain.zone') }}</span>
          <select
            v-model.number="selectedPatternId"
            required
            class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 font-mono dark:border-slate-700 dark:bg-slate-950"
          >
            <option v-for="p in patterns" :key="p.id" :value="p.id">{{ p.pattern }}</option>
          </select>
        </label>
        <label class="block space-y-1">
          <span class="text-sm font-medium">{{ t('domain.description') }}</span>
          <input v-model="description" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 dark:border-slate-700" />
        </label>
        <p v-if="composedFqdn" class="md:col-span-3 text-sm text-slate-500">
          {{ t('domain.will_create') }}:
          <span class="font-mono text-slate-800 dark:text-slate-200">{{ composedFqdn }}</span>
        </p>
        <div class="md:col-span-3">
          <button
            class="btn btn-primary"
            :class="{ 'btn-busy': loading }"
            type="submit"
            :disabled="loading || !composedFqdn"
          >
            {{ loading ? t('common.loading') : t('domain.create') }}
          </button>
        </div>
      </form>
    </section>

    <section class="overflow-hidden rounded-lg border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
      <table class="min-w-full text-sm">
        <thead class="bg-slate-50 text-left text-slate-500 dark:bg-slate-950/60">
          <tr>
            <th class="px-2.5 py-1 font-medium">{{ t('domain.name') }}</th>
            <th class="px-2.5 py-1 font-medium">IPv4</th>
            <th class="px-2.5 py-1 font-medium">IPv6</th>
            <th class="px-2.5 py-1 font-medium">{{ t('domain.description') }}</th>
            <th class="px-2.5 py-1 font-medium"></th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="!domains.length">
            <td class="px-3 py-3 text-slate-500" colspan="5">{{ t('domain.empty') }}</td>
          </tr>
          <tr v-for="d in domains" :key="d.id" class="border-t border-slate-100 dark:border-slate-800">
            <td class="px-2.5 py-1 font-mono">{{ d.pattern }}</td>
            <td class="px-2.5 py-1 font-mono">{{ d.ipv4 || '—' }}</td>
            <td class="px-2.5 py-1 font-mono">{{ d.ipv6 || '—' }}</td>
            <td class="px-2.5 py-1 text-slate-600 dark:text-slate-400">{{ d.description || '—' }}</td>
            <td class="px-2.5 py-1 text-right">
              <RouterLink class="btn btn-ghost" :to="`/domains/${d.id}`">{{ t('domain.edit') }}</RouterLink>
            </td>
          </tr>
        </tbody>
      </table>
    </section>
  </div>
</template>
