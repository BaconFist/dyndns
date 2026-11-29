<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { useRoute, RouterLink } from 'vue-router'
import { api } from '../api'

type DocsPayload = {
  title: string
  slug: string
  pages: Record<string, string>
  content_html: string
}

const route = useRoute()
const data = ref<DocsPayload | null>(null)
const error = ref('')

async function load() {
  error.value = ''
  try {
    const slug = typeof route.params.slug === 'string' ? route.params.slug : ''
    data.value = slug ? await api.get(`/api/docs/${slug}`) : await api.get('/api/docs')
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Error'
  }
}

onMounted(load)
watch(() => route.params.slug, load)
</script>

<template>
  <div class="space-y-4">
    <header>
      <h1 class="text-xl font-semibold tracking-tight">{{ data?.title || 'Docs' }}</h1>
    </header>
    <p v-if="error" class="alert alert-error">{{ error }}</p>
    <div v-else-if="!data" class="text-slate-500">Loading…</div>
    <div v-else class="grid gap-4 lg:grid-cols-[14rem_minmax(0,1fr)]">
      <aside class="rounded-lg border border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-900">
        <nav class="space-y-1">
          <RouterLink
            v-for="(label, slug) in data.pages"
            :key="slug"
            :to="`/docs/${slug}`"
            class="block rounded px-2 py-1.5 text-sm text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800"
            active-class="!bg-teal-50 !text-teal-800 dark:!bg-teal-950/50 dark:!text-teal-200"
          >
            {{ label }}
          </RouterLink>
        </nav>
      </aside>
      <article class="prose prose-slate max-w-none rounded-lg border border-slate-200 bg-white p-4 dark:prose-invert dark:border-slate-800 dark:bg-slate-900" v-html="data.content_html" />
    </div>
  </div>
</template>
