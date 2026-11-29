<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api } from '../api'
import { session } from '../auth'

type Meta = { label: string; help: string; type: string; group: string }
type MailTemplate = {
  label: string
  placeholders: string[]
  subject: string
  body: string
}
type Catalog = { locale: string; source: string; bytes: number; mtime: string }

const { t } = useI18n()
const settings = reactive<Record<string, string>>({})
const meta = ref<Record<string, Meta>>({})
const groups = ref<Record<string, string>>({})
const locales = ref<string[]>(['en', 'de'])
const message = ref('')
const error = ref('')
const loading = ref(true)
const testTo = ref('')
const testing = ref(false)
const templates = ref<Record<string, MailTemplate>>({})
const catalogs = ref<Catalog[]>([])
const yamlLocale = ref('de')
const yamlText = ref('')

const groupOrder = ['app', 'dns', 'mail', 'security']

const groupedKeys = computed(() => {
  const out: Record<string, string[]> = {}
  for (const [key, m] of Object.entries(meta.value)) {
    out[m.group] ||= []
    out[m.group].push(key)
  }
  return out
})

async function loadExtras() {
  const [mail, i18n] = await Promise.all([
    api.get<{ templates: Record<string, MailTemplate> }>('/api/settings/mail-templates'),
    api.get<{ catalogs: Catalog[] }>('/api/settings/translations'),
  ])
  templates.value = mail.templates || {}
  catalogs.value = i18n.catalogs || []
}

onMounted(async () => {
  try {
    const data = await api.get<{
      settings: Record<string, string>
      meta: Record<string, Meta>
      groups: Record<string, string>
      locales: string[]
    }>('/api/settings')
    Object.assign(settings, data.settings)
    meta.value = data.meta
    groups.value = data.groups
    locales.value = data.locales || locales.value
    testTo.value = session.user?.email || ''
    await loadExtras()
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  } finally {
    loading.value = false
  }
})

async function save() {
  message.value = ''
  error.value = ''
  try {
    const payload: Record<string, string | boolean> = { ...settings }
    for (const [key, m] of Object.entries(meta.value)) {
      if (m.type === 'checkbox') {
        payload[key] = settings[key] === '1'
      }
    }
    const data = await api.post<{ settings: Record<string, string> }>('/api/settings', { settings: payload })
    Object.keys(settings).forEach((k) => delete settings[k])
    Object.assign(settings, data.settings)
    message.value = t('settings.saved')
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  }
}

async function sendTestMail() {
  message.value = ''
  error.value = ''
  testing.value = true
  try {
    await api.post('/api/settings/test-mail', { to: testTo.value })
    message.value = t('settings.mail_test_ok')
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  } finally {
    testing.value = false
  }
}

async function saveTemplates() {
  message.value = ''
  error.value = ''
  try {
    const data = await api.post<{ message?: string; templates: Record<string, MailTemplate> }>(
      '/api/settings/mail-templates',
      { templates: templates.value },
    )
    templates.value = data.templates || templates.value
    message.value = data.message || t('mail_templates.saved')
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  }
}

async function onYamlFile(event: Event) {
  const file = (event.target as HTMLInputElement).files?.[0]
  if (!file) return
  yamlText.value = await file.text()
}

async function saveTranslation() {
  message.value = ''
  error.value = ''
  try {
    const data = await api.post<{ message?: string; catalogs: Catalog[] }>('/api/settings/translations', {
      locale: yamlLocale.value,
      yaml: yamlText.value,
    })
    catalogs.value = data.catalogs || catalogs.value
    message.value = data.message || t('translations.save')
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  }
}

async function downloadCatalog(locale: string) {
  const data = await api.get<{ content: string }>(`/api/settings/translations/${locale}`)
  const blob = new Blob([data.content], { type: 'text/yaml' })
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = `${locale}.yaml`
  a.click()
  URL.revokeObjectURL(url)
}

function placeholderToken(name: string): string {
  return `{{${name}}}`
}

async function deleteCatalog(locale: string) {
  if (!confirm(t('translations.confirm_delete'))) return
  message.value = ''
  error.value = ''
  try {
    const data = await api.del<{ message?: string; catalogs: Catalog[] }>(`/api/settings/translations/${locale}`)
    catalogs.value = data.catalogs || catalogs.value
    message.value = data.message || t('translations.confirm_delete')
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  }
}
</script>

<template>
  <div class="space-y-4">
    <header>
      <h1 class="text-xl font-semibold tracking-tight">{{ t('nav.settings') }}</h1>
      <p class="mt-0.5 max-w-2xl text-sm text-slate-600 dark:text-slate-400">{{ t('settings.lede') }}</p>
    </header>

    <p v-if="loading" class="text-slate-500">{{ t('common.loading') }}</p>
    <p v-if="error" class="alert alert-error">{{ error }}</p>
    <p v-if="message" class="alert alert-ok">{{ message }}</p>

    <form v-if="!loading" class="space-y-4" @submit.prevent="save">
      <section
        v-for="group in groupOrder"
        :key="group"
        class="rounded-lg border border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-900"
      >
        <h2 class="text-sm font-semibold">{{ groups[group] || group }}</h2>
        <div class="mt-2 space-y-3">
          <div v-for="key in groupedKeys[group] || []" :key="key">
            <label v-if="meta[key].type === 'checkbox'" class="flex items-start gap-3">
              <input v-model="settings[key]" type="checkbox" true-value="1" false-value="0" class="mt-1" />
              <span>
                <span class="block text-sm font-medium">{{ meta[key].label }}</span>
                <span class="mt-1 block text-xs text-slate-500">{{ meta[key].help }}</span>
              </span>
            </label>

            <label v-else-if="meta[key].type === 'select' && key === 'app.default_locale'" class="block space-y-1">
              <span class="text-sm font-medium">{{ meta[key].label }}</span>
              <select v-model="settings[key]" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 dark:border-slate-700">
                <option v-for="loc in locales" :key="loc" :value="loc">{{ loc.toUpperCase() }}</option>
              </select>
              <span class="block text-xs text-slate-500">{{ meta[key].help }}</span>
            </label>

            <label v-else-if="meta[key].type === 'textarea'" class="block space-y-1">
              <span class="text-sm font-medium">{{ meta[key].label }}</span>
              <textarea v-model="settings[key]" rows="4" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 font-mono dark:border-slate-700" />
              <span class="block text-xs text-slate-500">{{ meta[key].help }}</span>
            </label>

            <label v-else class="block space-y-1">
              <span class="text-sm font-medium">{{ meta[key].label }}</span>
              <input
                v-model="settings[key]"
                :type="meta[key].type === 'number' ? 'number' : 'text'"
                class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 font-mono dark:border-slate-700"
              />
              <span class="block text-xs text-slate-500">{{ meta[key].help }}</span>
            </label>
          </div>
        </div>

        <div v-if="group === 'mail'" class="mt-3 space-y-3 border-t border-slate-100 pt-5 dark:border-slate-800">
          <h3 class="font-semibold">{{ t('settings.test_mail') }}</h3>
          <p class="text-sm text-slate-500">{{ t('settings.test_mail_help') }}</p>
          <p class="text-xs text-slate-500">{{ t('settings.test_mail_save_hint') }}</p>
          <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
            <label class="block flex-1 space-y-1">
              <span class="text-sm font-medium">{{ t('auth.email') }}</span>
              <input v-model="testTo" type="email" required class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 dark:border-slate-700" />
            </label>
            <button
              class="btn btn-secondary"
              type="button"
              :disabled="testing"
              @click="sendTestMail"
            >
              {{ testing ? t('common.loading') : t('settings.send_test') }}
            </button>
          </div>
        </div>
      </section>

      <button class="btn btn-primary" type="submit">
        {{ t('common.save') }}
      </button>
    </form>

    <section v-if="!loading" class="space-y-3 rounded-lg border border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-900">
      <h2 class="text-sm font-semibold">{{ t('mail_templates.title') }}</h2>
      <p class="text-sm text-slate-500">{{ t('mail_templates.lede') }}</p>
      <div v-for="(tpl, key) in templates" :key="key" class="space-y-2 border-t border-slate-100 pt-3 dark:border-slate-800">
        <h3 class="text-sm font-medium">{{ tpl.label }} <span class="font-mono text-xs text-slate-500">({{ key }})</span></h3>
        <p class="text-xs text-slate-500">
          {{ t('mail_templates.placeholders') }}:
          <code v-for="p in tpl.placeholders" :key="p" class="mr-2">{{ placeholderToken(p) }}</code>
        </p>
        <label class="block space-y-1">
          <span class="text-sm font-medium">{{ t('mail_templates.subject') }}</span>
          <input v-model="tpl.subject" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 dark:border-slate-700" />
        </label>
        <label class="block space-y-1">
          <span class="text-sm font-medium">{{ t('mail_templates.body') }}</span>
          <textarea v-model="tpl.body" rows="6" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 font-mono text-xs dark:border-slate-700" />
        </label>
      </div>
      <button class="btn btn-primary" type="button" @click="saveTemplates">{{ t('common.save') }}</button>
    </section>

    <section v-if="!loading" class="space-y-3 rounded-lg border border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-900">
      <h2 class="text-sm font-semibold">{{ t('translations.title') }}</h2>
      <p class="text-sm text-slate-500">{{ t('translations.lede') }}</p>
      <p class="text-xs text-slate-500">{{ t('translations.upload_help') }}</p>
      <label class="block space-y-1">
        <span class="text-sm font-medium">{{ t('translations.locale') }}</span>
        <input v-model="yamlLocale" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 font-mono dark:border-slate-700" />
        <span class="block text-xs text-slate-500">{{ t('translations.locale_help') }}</span>
      </label>
      <label class="block space-y-1">
        <span class="text-sm font-medium">{{ t('translations.file') }}</span>
        <input type="file" accept=".yaml,.yml,text/yaml,text/plain" @change="onYamlFile" />
      </label>
      <label class="block space-y-1">
        <span class="text-sm font-medium">{{ t('translations.paste') }}</span>
        <textarea v-model="yamlText" rows="8" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 font-mono text-xs dark:border-slate-700" />
      </label>
      <button class="btn btn-primary" type="button" @click="saveTranslation">{{ t('translations.save') }}</button>

      <h3 class="pt-2 text-sm font-semibold">{{ t('translations.list') }}</h3>
      <table class="min-w-full text-sm">
        <thead class="text-left text-slate-500">
          <tr>
            <th class="py-1 pr-3">{{ t('translations.locale') }}</th>
            <th class="py-1 pr-3">{{ t('translations.source') }}</th>
            <th class="py-1 pr-3"></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in catalogs" :key="row.locale" class="border-t border-slate-100 dark:border-slate-800">
            <td class="py-1 pr-3 font-mono text-xs">{{ row.locale }}</td>
            <td class="py-1 pr-3 text-xs">{{ row.source }} · {{ row.bytes }} B</td>
            <td class="py-1 pr-3 text-xs">
              <button class="text-teal-700 underline dark:text-teal-300" type="button" @click="downloadCatalog(row.locale)">{{ t('translations.download') }}</button>
              <button
                v-if="row.source !== 'bundled'"
                class="ml-3 text-rose-700 underline dark:text-rose-300"
                type="button"
                @click="deleteCatalog(row.locale)"
              >{{ t('common.delete') }}</button>
            </td>
          </tr>
        </tbody>
      </table>
    </section>
  </div>
</template>
