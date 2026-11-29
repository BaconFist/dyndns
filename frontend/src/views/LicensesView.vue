<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api } from '../api'

type PackageInfo = {
  name: string
  version: string
  license?: string
  description?: string
  project_url?: string
  source: string
}

const { t } = useI18n()
const backend = ref<PackageInfo[]>([])
const frontend = ref<PackageInfo[]>([])
const loading = ref(true)
const error = ref('')

const groups = computed(() => [
  { title: 'Composer / PHP', packages: backend.value },
  { title: 'npm / Frontend', packages: frontend.value },
])

onMounted(async () => {
  try {
    const data = await api.get<{ backend: PackageInfo[]; frontend: PackageInfo[] }>('/api/licenses')
    backend.value = data.backend || []
    frontend.value = data.frontend || []
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  } finally {
    loading.value = false
  }
})
</script>

<template>
  <div class="space-y-4">
    <header>
      <h1 class="text-xl font-semibold tracking-tight">{{ t('licenses.title') }}</h1>
      <p class="mt-0.5 text-sm text-slate-600 dark:text-slate-400">{{ t('licenses.lede') }}</p>
    </header>

    <p v-if="loading" class="text-slate-500">{{ t('common.loading') }}</p>
    <p v-else-if="error" class="alert alert-error">{{ error }}</p>

    <section v-else class="space-y-4">
      <div
        v-for="group in groups"
        :key="group.title"
        class="rounded-lg border border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-900"
      >
        <h2 class="text-sm font-semibold">{{ group.title }}</h2>
        <div class="mt-2 overflow-x-auto">
          <table class="min-w-full text-sm">
            <thead class="text-left text-slate-500">
              <tr>
                <th class="py-1 pr-3">{{ t('licenses.package') }}</th>
                <th class="py-1 pr-3">{{ t('licenses.version') }}</th>
                <th class="py-1 pr-3">{{ t('licenses.license') }}</th>
                <th class="py-1 pr-3">{{ t('licenses.info') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="pkg in group.packages" :key="pkg.name" class="border-t border-slate-100 dark:border-slate-800">
                <td class="py-1 pr-3 font-mono text-xs">
                  <a
                    v-if="pkg.project_url"
                    :href="pkg.project_url"
                    class="text-teal-700 underline underline-offset-2 dark:text-teal-300"
                    target="_blank"
                    rel="noreferrer noopener"
                  >{{ pkg.name }}</a>
                  <span v-else>{{ pkg.name }}</span>
                </td>
                <td class="py-1 pr-3 font-mono text-xs">{{ pkg.version }}</td>
                <td class="py-1 pr-3 text-xs">{{ pkg.license || '—' }}</td>
                <td class="py-1 pr-3 text-xs">{{ pkg.description || '—' }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </section>
  </div>
</template>
