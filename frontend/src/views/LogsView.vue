<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { api } from '../api'
import { session } from '../auth'

type UpdateRow = {
  created_at: string
  hostname: string
  status: string
  message: string
  client_ip?: string | null
  ipv4?: string | null
}

type SystemRow = {
  created_at: string
  level: string
  message: string
}

const { t } = useI18n()
const kind = ref<'updates' | 'system'>('updates')
const search = ref('')
const status = ref('')
const level = ref('')
const rows = ref<UpdateRow[]>([])
const systemRows = ref<SystemRow[]>([])
const statuses = ref<string[]>([])
const levels = ref<string[]>([])
const loading = ref(true)
const error = ref('')

const isAdmin = computed(() => session.user?.role === 'admin')
const systemErrorLevels = ['ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY']
const seenKey = {
  updates: 'dyndns-logs-seen-updates',
  system: 'dyndns-logs-seen-system',
} as const
const seenUpdates = ref(localStorage.getItem(seenKey.updates) || '')
const seenSystem = ref(localStorage.getItem(seenKey.system) || '')
const latestUpdateErrorAt = ref('')
const latestSystemErrorAt = ref('')

function newest(values: string[]): string {
  return values.reduce((max, value) => (value > max ? value : max), '')
}

function noteUpdateErrors(logs: UpdateRow[]) {
  latestUpdateErrorAt.value = newest(
    logs.filter((row) => row.status === 'error').map((row) => row.created_at || ''),
  )
}

function noteSystemErrors(logs: SystemRow[]) {
  latestSystemErrorAt.value = newest(
    logs.filter((row) => systemErrorLevels.includes(row.level)).map((row) => row.created_at || ''),
  )
}

function acknowledge(which: 'updates' | 'system') {
  const latest = which === 'updates' ? latestUpdateErrorAt.value : latestSystemErrorAt.value
  const seen = which === 'updates' ? seenUpdates : seenSystem
  if (latest === '' || latest <= seen.value) return
  seen.value = latest
  localStorage.setItem(seenKey[which], latest)
}

const updateHasErrors = computed(() => latestUpdateErrorAt.value !== '' && latestUpdateErrorAt.value > seenUpdates.value)
const systemHasErrors = computed(() => latestSystemErrorAt.value !== '' && latestSystemErrorAt.value > seenSystem.value)

function tabClass(active: boolean, hasErrors: boolean): string {
  if (active) {
    return hasErrors
      ? 'bg-teal-700 font-semibold text-white ring-2 ring-inset ring-rose-400'
      : 'bg-teal-700 font-semibold text-white'
  }
  return hasErrors
    ? 'font-medium text-rose-700 ring-1 ring-inset ring-rose-400 dark:text-rose-300 dark:ring-rose-500'
    : 'text-slate-600 dark:text-slate-300'
}

async function loadSummaries() {
  try {
    const updates = await api.get<{ logs: UpdateRow[]; statuses?: string[] }>('/api/logs?kind=updates')
    statuses.value = updates.statuses || []
    noteUpdateErrors(updates.logs || [])
    if (kind.value === 'updates' && !status.value && !search.value) {
      rows.value = updates.logs || []
    }
    if (isAdmin.value) {
      const system = await api.get<{ logs: SystemRow[]; levels?: string[] }>('/api/logs?kind=system')
      levels.value = system.levels || []
      noteSystemErrors(system.logs || [])
      if (kind.value === 'system' && !level.value && !search.value) {
        systemRows.value = system.logs || []
      }
    }
    acknowledge(kind.value)
  } catch {
    // Indicators stay empty; the visible table load reports the error.
  }
}

async function load() {
  loading.value = true
  error.value = ''
  try {
    const params = new URLSearchParams()
    params.set('kind', kind.value)
    if (search.value) params.set('search', search.value)
    if (kind.value === 'system') {
      if (level.value) params.set('level', level.value)
      const data = await api.get<{ logs: SystemRow[]; levels?: string[] }>(`/api/logs?${params.toString()}`)
      systemRows.value = data.logs || []
      levels.value = data.levels || levels.value
      if (!search.value && !level.value) noteSystemErrors(systemRows.value)
    } else {
      if (status.value) params.set('status', status.value)
      const data = await api.get<{ logs: UpdateRow[]; statuses?: string[] }>(`/api/logs?${params.toString()}`)
      rows.value = data.logs || []
      statuses.value = data.statuses || statuses.value
      if (!search.value && !status.value) noteUpdateErrors(rows.value)
    }
    acknowledge(kind.value)
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  } finally {
    loading.value = false
  }
}

watch(kind, () => {
  search.value = ''
  status.value = ''
  level.value = ''
  load()
})

onMounted(async () => {
  await loadSummaries()
  await load()
})
</script>

<template>
  <div class="space-y-4">
    <header>
      <h1 class="text-xl font-semibold tracking-tight">{{ t('logs.title') }}</h1>
      <p class="mt-0.5 text-sm text-slate-600 dark:text-slate-400">{{ t('logs.lede') }}</p>
    </header>

    <div v-if="isAdmin" class="flex gap-1 rounded-lg border border-slate-200 bg-white p-1 dark:border-slate-800 dark:bg-slate-900">
      <button
        class="inline-flex items-center gap-1.5 rounded px-3 py-1.5 text-sm"
        :class="tabClass(kind === 'updates', updateHasErrors)"
        type="button"
        @click="kind = 'updates'"
      >
        {{ t('logs.kind_updates') }}
        <span v-if="updateHasErrors" class="inline-block h-1.5 w-1.5 rounded-full bg-rose-400" aria-hidden="true" />
      </button>
      <button
        class="inline-flex items-center gap-1.5 rounded px-3 py-1.5 text-sm"
        :class="tabClass(kind === 'system', systemHasErrors)"
        type="button"
        @click="kind = 'system'"
      >
        {{ t('logs.kind_system') }}
        <span v-if="systemHasErrors" class="inline-block h-1.5 w-1.5 rounded-full bg-rose-400" aria-hidden="true" />
      </button>
    </div>

    <form class="grid gap-3 rounded-lg border border-slate-200 bg-white p-3 md:grid-cols-[minmax(0,1fr)_12rem_auto] dark:border-slate-800 dark:bg-slate-900" @submit.prevent="load">
      <input v-model="search" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 dark:border-slate-700" :placeholder="kind === 'system' ? t('logs.system_search') : t('logs.search_placeholder')" />
      <select v-if="kind === 'updates'" v-model="status" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 dark:border-slate-700">
        <option value="">{{ t('logs.all_statuses') }}</option>
        <option v-for="value in statuses" :key="value" :value="value">{{ value }}</option>
      </select>
      <select v-else v-model="level" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 dark:border-slate-700">
        <option value="">{{ t('logs.all_levels') }}</option>
        <option v-for="value in levels" :key="value" :value="value">{{ value }}</option>
      </select>
      <button class="btn btn-primary" type="submit">{{ t('logs.filter') }}</button>
    </form>

    <p v-if="loading" class="text-slate-500">{{ t('common.loading') }}</p>
    <p v-else-if="error" class="alert alert-error">{{ error }}</p>

    <div v-else-if="kind === 'system'" class="overflow-x-auto rounded-lg border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
      <p class="px-3 py-2 text-xs text-slate-500">{{ t('logs.system_help') }}</p>
      <table class="min-w-full text-sm">
        <thead class="text-left text-slate-500">
          <tr>
            <th class="px-3 py-2">{{ t('table.time') }}</th>
            <th class="px-3 py-2">{{ t('logs.level') }}</th>
            <th class="px-3 py-2">{{ t('table.message') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="(row, i) in systemRows"
            :key="i"
            class="border-t border-slate-100 dark:border-slate-800"
            :class="['ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY'].includes(row.level) ? 'bg-rose-50/80 dark:bg-rose-950/40' : ''"
          >
            <td class="px-3 py-2 font-mono text-xs whitespace-nowrap">{{ row.created_at || '—' }}</td>
            <td class="px-3 py-2 font-mono text-xs">{{ row.level }}</td>
            <td class="px-3 py-2 font-mono text-xs whitespace-pre-wrap">{{ row.message }}</td>
          </tr>
        </tbody>
      </table>
      <p v-if="systemRows.length === 0" class="px-3 py-3 text-sm text-slate-500">{{ t('logs.empty_system') }}</p>
    </div>

    <div v-else class="overflow-x-auto rounded-lg border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
      <table class="min-w-full text-sm">
        <thead class="text-left text-slate-500">
          <tr>
            <th class="px-3 py-2">{{ t('table.time') }}</th>
            <th class="px-3 py-2">{{ t('table.hostname') }}</th>
            <th class="px-3 py-2">{{ t('table.ipv4') }}</th>
            <th class="px-3 py-2">{{ t('table.status') }}</th>
            <th class="px-3 py-2">{{ t('table.message') }}</th>
            <th class="px-3 py-2">{{ t('table.client_ip') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="(row, i) in rows" :key="i" class="border-t border-slate-100 dark:border-slate-800" :class="row.status === 'error' ? 'bg-rose-50/80 dark:bg-rose-950/40' : ''">
            <td class="px-3 py-2 font-mono text-xs whitespace-nowrap">{{ row.created_at }}</td>
            <td class="px-3 py-2 font-mono text-xs">{{ row.hostname }}</td>
            <td class="px-3 py-2 font-mono text-xs">{{ row.ipv4 || '—' }}</td>
            <td class="px-3 py-2 font-mono text-xs">{{ row.status }}</td>
            <td class="px-3 py-2 text-xs">{{ row.message }}</td>
            <td class="px-3 py-2 font-mono text-xs">{{ row.client_ip || '—' }}</td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>
