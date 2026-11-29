<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api } from '../api'

const { t } = useI18n()
const hosts = ref<any[]>([])
const domains = ref<any[]>([])
const hostname = ref('')
const domainId = ref<number | null>(null)
const error = ref('')

async function load() {
  const data = await api.get<any>('/api/hosts')
  hosts.value = data.hosts
  domains.value = data.domains
  if (!domainId.value && domains.value[0]) domainId.value = domains.value[0].id
}

async function createHost() {
  error.value = ''
  try {
    await api.post('/api/hosts', { hostname: hostname.value, domain_id: domainId.value })
    hostname.value = ''
    await load()
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  }
}

onMounted(async () => {
  try { await load() } catch (e) { error.value = e instanceof Error ? e.message : t('common.error') }
})
</script>

<template>
  <div class="space-y-4">
    <header>
      <h1 class="text-xl font-semibold tracking-tight">{{ t('host.title') }}</h1>
      <p class="mt-0.5 text-sm text-slate-600 dark:text-slate-400">{{ t('host.lede') }}</p>
    </header>

    <section class="rounded-lg border border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-900">
      <h2 class="font-semibold">{{ t('host.create') }}</h2>
      <form class="mt-2 grid gap-2 md:grid-cols-3" @submit.prevent="createHost">
        <label class="block space-y-1">
          <span class="text-sm font-medium">{{ t('domain.title') }}</span>
          <select v-model="domainId" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 dark:border-slate-700">
            <option v-for="d in domains" :key="d.id" :value="d.id">{{ d.pattern }}</option>
          </select>
        </label>
        <label class="block space-y-1 md:col-span-2">
          <span class="text-sm font-medium">{{ t('host.hostname') }}</span>
          <input v-model="hostname" required class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 font-mono dark:border-slate-700" placeholder="mail.dyn.example.com" />
        </label>
        <div class="md:col-span-3">
          <p v-if="error" class="mb-2 text-sm text-rose-600">{{ error }}</p>
          <button class="btn btn-primary" type="submit">{{ t('host.create') }}</button>
        </div>
      </form>
    </section>

    <section class="overflow-hidden rounded-lg border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
      <table class="min-w-full text-sm">
        <thead class="bg-slate-50 text-left text-slate-500 dark:bg-slate-950/60">
          <tr>
            <th class="px-2.5 py-1">{{ t('host.hostname') }}</th>
            <th class="px-2.5 py-1">IPv4</th>
            <th class="px-2.5 py-1">IPv6</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="h in hosts" :key="h.id" class="border-t border-slate-100 dark:border-slate-800">
            <td class="px-2.5 py-1 font-mono">{{ h.hostname }}</td>
            <td class="px-2.5 py-1 font-mono">{{ h.ipv4 || '—' }}</td>
            <td class="px-2.5 py-1 font-mono">{{ h.ipv6 || '—' }}</td>
          </tr>
        </tbody>
      </table>
    </section>
  </div>
</template>
