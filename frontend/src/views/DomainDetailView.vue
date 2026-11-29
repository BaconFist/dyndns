<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, RouterLink } from 'vue-router'
import { api } from '../api'

type ZoneRecord = { id: number; name: string; fqdn: string; type: string; content: string; priority: number | null; ttl: number }

const { t } = useI18n()
const route = useRoute()
const id = computed(() => Number(route.params.id))

const loading = ref(true)
const error = ref('')
const warning = ref('')
const message = ref('')
const domain = ref<any>(null)
const allowedPattern = ref<string | null>(null)
const zoneRecords = ref<ZoneRecord[]>([])
const update = ref<any>(null)
type StatusRow = {
  resolver: string
  group: string
  type: string
  name: string
  expected_label: string
  seen_label: string
  status: string
  ok: boolean
  error?: string | null
}
type StatusCheck = {
  hostname: string
  rows: StatusRow[]
  all_ok: boolean
  ran: boolean
  resolvers: string[]
}

const statusCheck = ref<StatusCheck | null>(null)
const checking = ref(false)
const recordTypes = ref<string[]>(['A', 'AAAA', 'MX', 'TXT', 'CNAME', 'NS'])

type SortKey = 'resolver' | 'expected_label' | 'seen_label' | 'status'
const sortKey = ref<SortKey>('resolver')
const sortDir = ref<'asc' | 'desc'>('asc')

const ips = reactive({ ipv4: '', ipv6: '' })
const form = reactive({ name: 'mail', type: 'TXT', content: 'v=spf1 mx -all', priority: 10, ttl: 300 })

function toggleSort(key: SortKey) {
  if (sortKey.value === key) {
    sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc'
    return
  }
  sortKey.value = key
  sortDir.value = 'asc'
}

function sortIndicator(key: SortKey): string {
  if (sortKey.value !== key) return ''
  return sortDir.value === 'asc' ? ' ↑' : ' ↓'
}

function sortedRows(rows: StatusRow[]): StatusRow[] {
  const dir = sortDir.value === 'asc' ? 1 : -1
  const key = sortKey.value
  return [...rows].sort((a, b) => {
    const av = String(a[key] ?? '')
    const bv = String(b[key] ?? '')
    const primary = av.localeCompare(bv, undefined, { numeric: true, sensitivity: 'base' })
    if (primary !== 0) return primary * dir
    // Stable secondary: resolver → expected
    const byResolver = a.resolver.localeCompare(b.resolver)
    if (byResolver !== 0) return byResolver
    return a.expected_label.localeCompare(b.expected_label)
  })
}

const dyndnsRows = computed(() =>
  sortedRows(statusCheck.value?.rows.filter((r) => r.group === 'dyndns') || []),
)
const zoneCheckRows = computed(() =>
  sortedRows(statusCheck.value?.rows.filter((r) => r.group === 'zone') || []),
)

async function load() {
  loading.value = true
  error.value = ''
  try {
    const data = await api.get<any>(`/api/domains/${id.value}`)
    domain.value = data.domain
    allowedPattern.value = data.allowed_pattern || null
    zoneRecords.value = data.zone_records || []
    update.value = data.update
    recordTypes.value = data.record_types || recordTypes.value
    ips.ipv4 = data.domain?.ipv4 || ''
    ips.ipv6 = data.domain?.ipv6 || ''
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  } finally {
    loading.value = false
  }
}

async function checkStatus() {
  message.value = ''
  error.value = ''
  checking.value = true
  try {
    const data = await api.post<{ status_check: StatusCheck; all_ok: boolean }>(
      `/api/domains/${id.value}/check-status`,
    )
    statusCheck.value = data.status_check
    sortKey.value = 'resolver'
    sortDir.value = 'asc'
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  } finally {
    checking.value = false
  }
}

function statusLabel(status: string): string {
  if (status === 'ok') return t('domain.check_ok')
  return t('domain.check_failed')
}

async function saveIps() {
  message.value = ''
  error.value = ''
  warning.value = ''
  try {
    const data = await api.post<{ warnings?: string[] }>(`/api/domains/${id.value}/ip`, {
      ipv4: ips.ipv4,
      ipv6: ips.ipv6,
    })
    message.value = t('domain.ip_saved')
    if (data.warnings?.length) {
      warning.value = data.warnings.join(' ')
    }
    await load()
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  }
}

async function addRecord() {
  message.value = ''
  error.value = ''
  try {
    const payload: Record<string, unknown> = {
      name: form.name,
      type: form.type,
      content: form.content,
      ttl: form.ttl,
    }
    if (form.type === 'MX') payload.priority = form.priority
    await api.post(`/api/domains/${id.value}/records`, payload)
    form.content = ''
    await load()
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  }
}

async function deleteRecord(recordId: number) {
  if (!confirm(t('domain.confirm_delete_record'))) return
  await api.del(`/api/domains/${id.value}/records/${recordId}`)
  await load()
}

async function copyText(text: string) {
  try {
    await navigator.clipboard.writeText(text)
    message.value = t('domain.copied')
  } catch {
    message.value = text
  }
}

onMounted(load)

const zoneExample = computed(() =>
  t('domain.zone_example').replace('{zone}', domain.value?.pattern || 'foo.d.example.com'),
)
</script>

<template>
  <div class="space-y-4">
    <header>
      <RouterLink class="text-sm text-teal-700 dark:text-teal-300" to="/domains">← {{ t('domain.title') }}</RouterLink>
      <h1 class="mt-2 font-mono text-xl font-semibold tracking-tight">{{ domain?.pattern || '…' }}</h1>
      <p class="mt-0.5 max-w-3xl text-sm text-slate-600 dark:text-slate-400">{{ t('domain.detail_lede') }}</p>
      <p v-if="allowedPattern" class="mt-1 text-xs text-slate-500">
        {{ t('domain.under_pattern') }} <span class="font-mono">{{ allowedPattern }}</span>
      </p>
    </header>

    <p v-if="loading" class="text-slate-500">{{ t('common.loading') }}</p>
    <p v-if="error" class="alert alert-error">{{ error }}</p>
    <p v-if="warning" class="alert alert-warn">{{ warning }}</p>
    <p v-if="message" class="alert alert-ok">{{ message }}</p>

    <template v-if="domain">
      <section class="rounded-lg border border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-900">
        <h2 class="text-sm font-semibold">{{ t('domain.dyndns') }}</h2>
        <p class="mt-2 text-sm text-slate-600 dark:text-slate-400">{{ t('domain.dyndns_help') }}</p>

        <div class="mt-2 grid gap-2 md:grid-cols-2">
          <div class="rounded-md border border-slate-100 p-3 dark:border-slate-800">
            <div class="text-xs text-slate-500">IPv4</div>
            <div class="mt-1 font-mono text-base">{{ domain.ipv4 || '—' }}</div>
            <div class="mt-1 text-xs text-slate-500">{{ domain.last_ipv4_update || t('dashboard.never') }}</div>
          </div>
          <div class="rounded-md border border-slate-100 p-3 dark:border-slate-800">
            <div class="text-xs text-slate-500">IPv6</div>
            <div class="mt-1 font-mono text-base">{{ domain.ipv6 || '—' }}</div>
            <div class="mt-1 text-xs text-slate-500">{{ domain.last_ipv6_update || t('dashboard.never') }}</div>
          </div>
        </div>

        <form class="mt-3 grid gap-2 md:grid-cols-2" @submit.prevent="saveIps">
          <label class="block space-y-1">
            <span class="text-sm font-medium">IPv4</span>
            <input v-model="ips.ipv4" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 font-mono dark:border-slate-700" placeholder="203.0.113.10" />
          </label>
          <label class="block space-y-1">
            <span class="text-sm font-medium">IPv6</span>
            <input v-model="ips.ipv6" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 font-mono dark:border-slate-700" placeholder="2001:db8::1" />
          </label>
          <div class="md:col-span-2 flex flex-wrap gap-2">
            <button class="btn btn-primary" type="submit">{{ t('domain.save_ips') }}</button>
          </div>
        </form>

        <div v-if="update" class="mt-3 space-y-2">
          <h3 class="font-semibold">{{ t('domain.update_client') }}</h3>
          <p class="text-xs text-slate-500">{{ t('domain.update_client_help') }}</p>
          <div class="flex flex-col gap-2 sm:flex-row sm:items-start">
            <code class="flex-1 break-all rounded-md bg-slate-50 px-2.5 py-1.5 text-xs dark:bg-slate-950">{{ update.url }}</code>
            <button class="btn btn-secondary" type="button" @click="copyText(update.url)">{{ t('domain.copy') }}</button>
          </div>
          <dl class="grid gap-2 text-sm md:grid-cols-3">
            <div>
              <dt class="text-xs text-slate-500">{{ t('domain.name') }}</dt>
              <dd class="font-mono text-xs">{{ update.domain }}</dd>
            </div>
            <div>
              <dt class="text-xs text-slate-500">{{ t('auth.email') }} / {{ t('domain.update_username') }}</dt>
              <dd class="font-mono text-xs">{{ update.username }}</dd>
            </div>
            <div>
              <dt class="text-xs text-slate-500">{{ t('domain.update_password') }}</dt>
              <dd class="break-all font-mono text-xs">{{ update.password }}</dd>
            </div>
          </dl>
        </div>
      </section>

      <section class="rounded-lg border border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-900">
        <h2 class="text-sm font-semibold">{{ t('domain.zone_records') }}</h2>
        <p class="mt-2 text-sm text-slate-600 dark:text-slate-400">{{ t('domain.zone_help') }}</p>
        <p class="mt-1 font-mono text-xs text-slate-500">{{ zoneExample }}</p>

        <form class="mt-3 grid gap-2 md:grid-cols-2 xl:grid-cols-5" @submit.prevent="addRecord">
          <label class="block space-y-1">
            <span class="text-sm font-medium">{{ t('domain.host') }}</span>
            <input v-model="form.name" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 font-mono dark:border-slate-700" placeholder="mail" />
          </label>
          <label class="block space-y-1">
            <span class="text-sm font-medium">{{ t('domain.type') }}</span>
            <select v-model="form.type" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 dark:border-slate-700">
              <option v-for="tt in recordTypes" :key="tt" :value="tt">{{ tt }}</option>
            </select>
          </label>
          <label v-if="form.type === 'MX'" class="block space-y-1">
            <span class="text-sm font-medium">{{ t('domain.priority') }}</span>
            <input v-model.number="form.priority" type="number" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 dark:border-slate-700" />
          </label>
          <label class="block space-y-1 md:col-span-2 xl:col-span-2">
            <span class="text-sm font-medium">{{ t('domain.value') }}</span>
            <input v-model="form.content" required class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 font-mono dark:border-slate-700" />
          </label>
          <div class="xl:col-span-5">
            <button class="btn btn-primary" type="submit">{{ t('domain.add_record') }}</button>
          </div>
        </form>

        <p v-if="!zoneRecords.length" class="mt-2 text-sm text-slate-500">{{ t('domain.empty_records') }}</p>
        <div v-else class="mt-2 overflow-x-auto">
          <table class="min-w-full text-sm">
            <thead class="text-left text-slate-500">
              <tr>
                <th class="py-1 pr-2">{{ t('domain.type') }}</th>
                <th class="py-1 pr-2">{{ t('domain.host') }}</th>
                <th class="py-1 pr-2">FQDN</th>
                <th class="py-1 pr-2">{{ t('domain.value') }}</th>
                <th v-if="zoneRecords.some((r) => r.type === 'MX')" class="py-1 pr-2">{{ t('domain.priority') }}</th>
                <th class="py-1"></th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in zoneRecords" :key="r.id" class="border-t border-slate-100 dark:border-slate-800">
                <td class="py-1 pr-2">{{ r.type }}</td>
                <td class="py-1 pr-2 font-mono">{{ r.name }}</td>
                <td class="py-1 pr-2 font-mono">{{ r.fqdn }}</td>
                <td class="max-w-xs break-all py-1 pr-2 font-mono">{{ r.content }}</td>
                <td v-if="zoneRecords.some((x) => x.type === 'MX')" class="py-1 pr-2 font-mono">{{ r.type === 'MX' ? (r.priority ?? '—') : '' }}</td>
                <td class="py-1 text-right">
                  <button class="btn btn-danger" type="button" @click="deleteRecord(r.id)">{{ t('domain.delete') }}</button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <section class="rounded-lg border border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-900">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div>
            <h2 class="text-sm font-semibold">{{ t('domain.dns_check_title') }}</h2>
            <p class="mt-1 text-sm text-slate-600 dark:text-slate-400">{{ t('domain.dns_check_help') }}</p>
          </div>
          <button
            class="btn btn-secondary"
            :class="{ 'btn-busy': checking }"
            type="button"
            :disabled="checking"
            @click="checkStatus"
          >
            {{ checking ? t('common.loading') : t('domain.check_status') }}
          </button>
        </div>

        <p v-if="statusCheck && !statusCheck.ran" class="mt-3 text-sm text-amber-800 dark:text-amber-200">
          {{ t('domain.dns_check_nothing') }}
        </p>

        <template v-if="statusCheck?.rows?.length">
          <p
            class="mt-3 rounded-md px-2.5 py-1.5 text-sm font-medium"
            :class="statusCheck.all_ok
              ? 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200'
              : 'bg-amber-50 text-amber-900 dark:bg-amber-950/40 dark:text-amber-100'"
          >
            {{ statusCheck.all_ok ? t('domain.status_ok') : t('domain.status_mismatch') }}
          </p>

          <div v-if="dyndnsRows.length" class="mt-3">
            <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ t('domain.check_group_dyndns') }}</h3>
            <div class="mt-1 overflow-x-auto">
              <table class="min-w-full text-sm">
                <thead class="text-left text-slate-500">
                  <tr>
                    <th class="py-1.5 pr-3">
                      <button class="font-medium hover:text-slate-800 dark:hover:text-slate-200" type="button" @click="toggleSort('resolver')">
                        {{ t('domain.check_resolver') }}{{ sortIndicator('resolver') }}
                      </button>
                    </th>
                    <th class="py-1.5 pr-3">
                      <button class="font-medium hover:text-slate-800 dark:hover:text-slate-200" type="button" @click="toggleSort('expected_label')">
                        {{ t('domain.check_expected') }}{{ sortIndicator('expected_label') }}
                      </button>
                    </th>
                    <th class="py-1.5 pr-3">
                      <button class="font-medium hover:text-slate-800 dark:hover:text-slate-200" type="button" @click="toggleSort('seen_label')">
                        {{ t('domain.check_actual') }}{{ sortIndicator('seen_label') }}
                      </button>
                    </th>
                    <th class="py-1.5">
                      <button class="font-medium hover:text-slate-800 dark:hover:text-slate-200" type="button" @click="toggleSort('status')">
                        {{ t('domain.check_status_col') }}{{ sortIndicator('status') }}
                      </button>
                    </th>
                  </tr>
                </thead>
                <tbody>
                  <tr
                    v-for="(r, i) in dyndnsRows"
                    :key="'d' + i"
                    class="border-t border-slate-100 dark:border-slate-800"
                  >
                    <td class="py-1.5 pr-3 font-mono text-xs">{{ r.resolver }}</td>
                    <td class="max-w-xs break-all py-1.5 pr-3 font-mono text-xs">{{ r.expected_label }}</td>
                    <td class="max-w-xs break-all py-1.5 pr-3 font-mono text-xs">{{ r.seen_label }}</td>
                    <td class="py-1.5">
                      <span
                        class="rounded px-1.5 py-0.5 text-xs font-semibold"
                        :class="r.ok
                          ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200'
                          : 'bg-rose-100 text-rose-800 dark:bg-rose-950 dark:text-rose-200'"
                      >{{ statusLabel(r.status) }}</span>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>

          <div v-if="zoneCheckRows.length" class="mt-4">
            <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ t('domain.check_group_zone') }}</h3>
            <div class="mt-1 overflow-x-auto">
              <table class="min-w-full text-sm">
                <thead class="text-left text-slate-500">
                  <tr>
                    <th class="py-1.5 pr-3">
                      <button class="font-medium hover:text-slate-800 dark:hover:text-slate-200" type="button" @click="toggleSort('resolver')">
                        {{ t('domain.check_resolver') }}{{ sortIndicator('resolver') }}
                      </button>
                    </th>
                    <th class="py-1.5 pr-3">
                      <button class="font-medium hover:text-slate-800 dark:hover:text-slate-200" type="button" @click="toggleSort('expected_label')">
                        {{ t('domain.check_expected') }}{{ sortIndicator('expected_label') }}
                      </button>
                    </th>
                    <th class="py-1.5 pr-3">
                      <button class="font-medium hover:text-slate-800 dark:hover:text-slate-200" type="button" @click="toggleSort('seen_label')">
                        {{ t('domain.check_actual') }}{{ sortIndicator('seen_label') }}
                      </button>
                    </th>
                    <th class="py-1.5">
                      <button class="font-medium hover:text-slate-800 dark:hover:text-slate-200" type="button" @click="toggleSort('status')">
                        {{ t('domain.check_status_col') }}{{ sortIndicator('status') }}
                      </button>
                    </th>
                  </tr>
                </thead>
                <tbody>
                  <tr
                    v-for="(r, i) in zoneCheckRows"
                    :key="'z' + i"
                    class="border-t border-slate-100 dark:border-slate-800"
                  >
                    <td class="py-1.5 pr-3 font-mono text-xs">{{ r.resolver }}</td>
                    <td class="max-w-xs break-all py-1.5 pr-3 font-mono text-xs">{{ r.expected_label }}</td>
                    <td class="max-w-xs break-all py-1.5 pr-3 font-mono text-xs">{{ r.seen_label }}</td>
                    <td class="py-1.5">
                      <span
                        class="rounded px-1.5 py-0.5 text-xs font-semibold"
                        :class="r.ok
                          ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200'
                          : 'bg-rose-100 text-rose-800 dark:bg-rose-950 dark:text-rose-200'"
                      >{{ statusLabel(r.status) }}</span>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
        </template>
      </section>
    </template>
  </div>
</template>
