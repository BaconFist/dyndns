<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { api } from '../api'

type UpdateRow = {
  created_at: string
  hostname: string
  ipv4?: string
  ipv6?: string
  status: string
  message?: string
}

type StaleHost = {
  hostname: string
  ipv4?: string
  ipv6?: string
  last_update_at?: string | null
}

type DayStat = { day: string; total: number; errors: number }

type StatusProblem = {
  code: string
  type?: string
  name?: string
  zone?: string
  expected?: string
  seen?: string
  resolver?: string
  error?: string | null
}

type DomainStatus = {
  id: number
  domain: string
  zone: string
  ipv4?: string | null
  ipv6?: string | null
  last_update_at?: string | null
  dns_ok: boolean
  ns_ok: boolean
  dns_problems: StatusProblem[]
  ns_problems: StatusProblem[]
  has_issue: boolean
}

type Dashboard = {
  domains: number
  hosts: number
  zones: number
  updates_24h: number
  errors_24h: number
  users: number | null
  dns_problems: number
  ns_problems: number
  recent_updates: UpdateRow[]
  stale_hosts: StaleHost[]
  updates_per_day: DayStat[]
  domain_status: DomainStatus[]
}

const { t } = useI18n()
const stats = ref<Dashboard | null>(null)
const error = ref('')

const maxDayTotal = computed(() => {
  const days = stats.value?.updates_per_day || []
  return Math.max(1, ...days.map((d) => Number(d.total) || 0))
})

const chartTicks = computed(() => {
  const max = maxDayTotal.value
  const mid = Math.max(1, Math.round(max / 2))
  return [max, mid, 0]
})

const chartDays = computed(() =>
  (stats.value?.updates_per_day || []).map((day) => {
    const total = Number(day.total) || 0
    const errors = Number(day.errors) || 0
    const ok = Math.max(0, total - errors)
    const totalHeight = Math.max(8, (total / maxDayTotal.value) * 100)
    const errorShare = total > 0 ? (errors / total) * 100 : 0
    const okShare = total > 0 ? (ok / total) * 100 : 0
    const label = day.day.slice(5).split('-').reverse().join('.')
    return {
      ...day,
      ok,
      errors,
      total,
      totalHeight,
      errorShare,
      okShare,
      label,
    }
  }),
)

const statusTitle = computed(() => {
  if (!stats.value) return ''
  return t('dashboard.status_title', {
    domains: stats.value.domains,
    zones: stats.value.zones,
  })
})

function formatProblem(p: StatusProblem): string {
  const type = p.type || 'DNS'
  if (p.code === 'no_ip') return t('dashboard.problem_no_ip')
  if (p.code === 'not_checked') return t('dashboard.problem_not_checked')
  if (p.code === 'ns_not_configured') return t('dashboard.problem_ns_not_configured')
  if (p.code === 'query_failed') {
    return t('dashboard.problem_query_failed', { type, error: p.error || '—' })
  }
  if (p.code === 'missing') {
    return t('dashboard.problem_missing', {
      type,
      expected: p.expected || '—',
      name: p.name || p.zone || '',
    })
  }
  if (p.code === 'mismatch') {
    return t('dashboard.problem_mismatch', {
      type,
      expected: p.expected || '—',
      seen: p.seen || '—',
    })
  }
  return p.code
}

function problemList(row: DomainStatus, kind: 'dns' | 'ns'): string {
  const list = kind === 'dns' ? row.dns_problems : row.ns_problems
  if (!list.length) return t('dashboard.ok')
  return list.map(formatProblem).join(' · ')
}

onMounted(async () => {
  try {
    stats.value = await api.get('/api/dashboard')
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  }
})
</script>

<template>
  <div class="space-y-4">
    <header>
      <h1 class="text-xl font-semibold tracking-tight">{{ t('nav.dashboard') }}</h1>
      <p class="mt-0.5 max-w-2xl text-sm text-slate-600 dark:text-slate-400">{{ t('dashboard.lede') }}</p>
    </header>

    <p v-if="error" class="text-rose-600">{{ error }}</p>
    <p v-else-if="!stats" class="text-slate-500">{{ t('common.loading') }}</p>

    <template v-else>
      <section
        class="rounded-lg border bg-white p-3 dark:bg-slate-900"
        :class="stats.dns_problems > 0 || stats.ns_problems > 0 ? 'border-rose-300 dark:border-rose-800' : 'border-slate-200 dark:border-slate-800'"
      >
        <h2 class="text-sm font-semibold">{{ statusTitle }}</h2>
        <p v-if="!stats.domain_status?.length" class="mt-2 text-sm text-slate-500">{{ t('dashboard.no_hosts_yet') }}</p>
        <div v-else class="mt-2 overflow-x-auto">
          <table class="min-w-full text-sm">
            <thead class="text-left text-slate-500">
              <tr>
                <th class="py-1 pr-3">{{ t('domain.zone') }}</th>
                <th class="py-1 pr-3">{{ t('domain.name') }}</th>
                <th class="py-1 pr-3">IPv4</th>
                <th class="py-1 pr-3">IPv6</th>
                <th class="py-1 pr-3">{{ t('dashboard.last_update') }}</th>
                <th class="py-1 pr-3">{{ t('dashboard.dns_col') }}</th>
                <th class="py-1 pr-3">{{ t('dashboard.ns_col') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="row in stats.domain_status"
                :key="row.id"
                class="border-t border-slate-100 dark:border-slate-800"
                :class="row.has_issue ? 'bg-rose-50/80 dark:bg-rose-950/40' : ''"
              >
                <td class="py-1.5 pr-3 font-mono text-xs align-top">{{ row.zone }}</td>
                <td class="py-1.5 pr-3 font-mono text-xs align-top">
                  <RouterLink class="text-teal-700 underline-offset-2 hover:underline dark:text-teal-400" :to="`/domains/${row.id}`">
                    {{ row.domain }}
                  </RouterLink>
                </td>
                <td class="py-1.5 pr-3 font-mono text-xs align-top">{{ row.ipv4 || '—' }}</td>
                <td class="py-1.5 pr-3 font-mono text-xs align-top break-all">{{ row.ipv6 || '—' }}</td>
                <td class="py-1.5 pr-3 font-mono text-xs align-top whitespace-nowrap">{{ row.last_update_at || t('dashboard.never') }}</td>
                <td class="py-1.5 pr-3 text-xs align-top" :class="row.dns_ok ? 'text-emerald-700 dark:text-emerald-400' : 'text-rose-700 dark:text-rose-300'">
                  {{ problemList(row, 'dns') }}
                </td>
                <td class="py-1.5 pr-3 text-xs align-top" :class="row.ns_ok ? 'text-emerald-700 dark:text-emerald-400' : 'text-rose-700 dark:text-rose-300'">
                  {{ problemList(row, 'ns') }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <section v-if="stats.updates_per_day?.length" class="rounded-lg border border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-900">
        <h2 class="text-sm font-semibold">{{ t('dashboard.chart_title') }}</h2>
        <div class="mt-2 flex items-start gap-3">
          <div class="flex h-40 w-10 flex-col justify-between pb-6 text-right text-[11px] text-slate-500">
            <div v-for="tick in chartTicks" :key="tick">{{ tick }}</div>
          </div>
          <div class="min-w-0 flex-1">
            <div class="relative h-40 border-l border-b border-slate-200 dark:border-slate-700">
              <div class="pointer-events-none absolute inset-0 flex flex-col justify-between">
                <div v-for="tick in chartTicks" :key="`line-${tick}`" class="border-t border-dashed border-slate-200 dark:border-slate-800" />
              </div>
              <div class="absolute inset-0 flex items-end gap-1 px-2 pb-1">
                <div
                  v-for="day in chartDays"
                  :key="day.day"
                  class="group flex min-w-0 flex-1 flex-col items-center justify-end"
                  :title="`${day.day}: ${day.total} total, ${day.errors} errors`"
                >
                  <div
                    class="flex w-full max-w-8 flex-col overflow-hidden rounded-t border border-slate-200 bg-slate-100 dark:border-slate-700 dark:bg-slate-800"
                    :style="{ height: `${day.totalHeight}%` }"
                  >
                    <div
                      v-if="day.errors > 0"
                      class="w-full bg-rose-500/80 dark:bg-rose-500"
                      :style="{ height: `${day.errorShare}%` }"
                    />
                    <div
                      v-if="day.ok > 0"
                      class="w-full bg-teal-600/80 dark:bg-teal-500/80"
                      :style="{ height: `${day.okShare}%` }"
                    />
                  </div>
                  <div class="mt-1 truncate text-[10px] text-slate-500">{{ day.label }}</div>
                </div>
              </div>
            </div>
            <div class="mt-2 flex flex-wrap gap-4 text-xs text-slate-500">
              <span class="inline-flex items-center gap-1">
                <span class="inline-block h-2.5 w-2.5 rounded-sm bg-teal-600/80 dark:bg-teal-500/80" />
                Success
              </span>
              <span class="inline-flex items-center gap-1">
                <span class="inline-block h-2.5 w-2.5 rounded-sm bg-rose-500/80 dark:bg-rose-500" />
                Errors
              </span>
            </div>
          </div>
        </div>
      </section>

      <div class="grid gap-3 xl:grid-cols-2">
        <section
          class="rounded-lg border bg-white p-3 dark:bg-slate-900"
          :class="stats.recent_updates?.some((row) => row.status === 'error') ? 'border-rose-300 dark:border-rose-800' : 'border-slate-200 dark:border-slate-800'"
        >
          <h2 class="text-sm font-semibold">{{ t('dashboard.recent') }}</h2>
          <p class="mt-1 text-xs text-slate-500">{{ t('dashboard.recent_help') }}</p>
          <p v-if="!stats.recent_updates?.length" class="mt-2 text-sm text-slate-500">{{ t('dashboard.no_updates') }}</p>
          <div v-else class="mt-2 overflow-x-auto">
            <table class="min-w-full text-sm">
              <thead class="text-left text-slate-500">
                <tr>
                  <th class="py-1 pr-2">{{ t('table.time') }}</th>
                  <th class="py-1 pr-2">{{ t('table.hostname') }}</th>
                  <th class="py-1 pr-2">IPv4</th>
                  <th class="py-1 pr-2">{{ t('table.status') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="(row, i) in stats.recent_updates"
                  :key="i"
                  class="border-t border-slate-100 dark:border-slate-800"
                  :class="row.status === 'error' ? 'bg-rose-50/80 dark:bg-rose-950/40' : ''"
                >
                  <td class="py-1 pr-2 font-mono text-xs">{{ row.created_at }}</td>
                  <td class="py-1 pr-2 font-mono">{{ row.hostname }}</td>
                  <td class="py-1 pr-2 font-mono">{{ row.ipv4 || '—' }}</td>
                  <td class="py-1 pr-2 text-xs" :class="row.status === 'error' ? 'text-rose-700 dark:text-rose-300' : 'text-emerald-700 dark:text-emerald-400'">
                    {{ row.status === 'error' ? (row.message || t('dashboard.update_failed')) : t('dashboard.ok') }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>

        <section class="rounded-lg border border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-900">
          <h2 class="text-sm font-semibold">{{ t('dashboard.stale') }}</h2>
          <p class="mt-1 text-sm text-slate-500">{{ t('dashboard.stale_help') }}</p>
          <p v-if="stats.domains === 0" class="mt-2 text-sm text-slate-500">{{ t('dashboard.no_hosts_yet') }}</p>
          <p v-else-if="!stats.stale_hosts?.length" class="mt-2 text-sm text-slate-500">{{ t('dashboard.no_stale') }}</p>
          <ul v-else class="mt-2 space-y-2 text-sm">
            <li v-for="h in stats.stale_hosts" :key="h.hostname" class="font-mono">
              {{ h.hostname }}
              <span class="text-slate-500">· {{ h.last_update_at || t('dashboard.never') }}</span>
            </li>
          </ul>
        </section>
      </div>
    </template>
  </div>
</template>
