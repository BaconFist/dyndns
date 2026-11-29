<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api } from '../api'
import { refreshSession } from '../auth'
import { setLocale } from '../i18n'

type Profile = {
  id: number
  email: string
  display_name: string
  locale: string
  role: string
  update_token: string
  totp_enabled: boolean
}

const { t } = useI18n()
const loading = ref(true)
const error = ref('')
const message = ref('')
const profile = ref<Profile | null>(null)
const updateUrl = ref('')
const totpPending = ref<string | null>(null)
const totpQr = ref<string | null>(null)
const locales = ref<string[]>(['en', 'de'])
const totpCode = ref('')

const form = reactive({
  display_name: '',
  locale: 'en',
  password: '',
})

async function load() {
  loading.value = true
  error.value = ''
  try {
    const data = await api.get<any>('/api/profile')
    profile.value = data.profile
    updateUrl.value = data.update_url || ''
    totpPending.value = data.totp_pending || null
    totpQr.value = data.totp_qr || null
    locales.value = data.locales || locales.value
    form.display_name = data.profile.display_name || ''
    form.locale = data.profile.locale || 'en'
    form.password = ''
    totpCode.value = ''
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  } finally {
    loading.value = false
  }
}

async function saveAccount() {
  message.value = ''
  error.value = ''
  try {
    await api.post('/api/profile', {
      display_name: form.display_name,
      locale: form.locale,
      password: form.password,
    })
    setLocale(form.locale)
    await refreshSession()
    message.value = t('profile.saved')
    await load()
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  }
}

async function regenToken() {
  if (!confirm(t('profile.token_confirm'))) return
  message.value = ''
  error.value = ''
  try {
    await api.post('/api/profile/token')
    message.value = t('profile.token_regenerated')
    await load()
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  }
}

async function start2fa() {
  message.value = ''
  error.value = ''
  try {
    await api.post('/api/profile/2fa', { action: 'start' })
    message.value = t('profile.2fa_scan')
    await load()
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  }
}

async function confirm2fa() {
  message.value = ''
  error.value = ''
  try {
    await api.post('/api/profile/2fa', { action: 'confirm', code: totpCode.value })
    message.value = t('profile.2fa_enabled')
    await load()
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  }
}

async function disable2fa() {
  message.value = ''
  error.value = ''
  try {
    await api.post('/api/profile/2fa', { action: 'disable', code: totpCode.value })
    message.value = t('profile.2fa_disabled')
    await load()
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  }
}

async function cancel2fa() {
  await api.post('/api/profile/2fa', { action: 'cancel' })
  await load()
}

async function copyToken() {
  if (!profile.value?.update_token) return
  try {
    await navigator.clipboard.writeText(profile.value.update_token)
    message.value = t('profile.copied')
  } catch {
    message.value = profile.value.update_token
  }
}

onMounted(load)
</script>

<template>
  <div class="space-y-4">
    <header>
      <h1 class="text-xl font-semibold tracking-tight">{{ t('nav.profile') }}</h1>
      <p class="mt-0.5 max-w-2xl text-sm text-slate-600 dark:text-slate-400">{{ t('profile.lede') }}</p>
    </header>

    <p v-if="loading" class="text-slate-500">{{ t('common.loading') }}</p>
    <p v-if="error" class="alert alert-error">{{ error }}</p>
    <p v-if="message" class="alert alert-ok">{{ message }}</p>

    <template v-if="profile">
      <section class="rounded-lg border border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-900">
        <h2 class="text-sm font-semibold">{{ t('profile.account') }}</h2>
        <form class="mt-2 grid max-w-xl gap-2" @submit.prevent="saveAccount">
          <label class="block space-y-1">
            <span class="text-sm font-medium">{{ t('auth.email') }}</span>
            <input :value="profile.email" disabled class="w-full rounded-md border border-slate-200 bg-slate-50 px-2.5 py-1.5 dark:border-slate-700 dark:bg-slate-950" />
          </label>
          <label class="block space-y-1">
            <span class="text-sm font-medium">{{ t('profile.display_name') }}</span>
            <input v-model="form.display_name" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 dark:border-slate-700" />
          </label>
          <label class="block space-y-1">
            <span class="text-sm font-medium">{{ t('nav.language') }}</span>
            <select v-model="form.locale" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 dark:border-slate-700">
              <option v-for="loc in locales" :key="loc" :value="loc">{{ loc.toUpperCase() }}</option>
            </select>
          </label>
          <label class="block space-y-1">
            <span class="text-sm font-medium">{{ t('profile.new_password') }}</span>
            <input v-model="form.password" type="password" minlength="8" autocomplete="new-password" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 dark:border-slate-700" :placeholder="t('profile.password_ph')" />
            <span class="text-xs text-slate-500">{{ t('profile.password_help') }}</span>
          </label>
          <div>
            <button class="btn btn-primary" type="submit">{{ t('common.save') }}</button>
          </div>
        </form>
      </section>

      <section class="rounded-lg border border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-900">
        <h2 class="text-sm font-semibold">{{ t('profile.update_creds') }}</h2>
        <p class="mt-2 text-sm text-slate-500">{{ t('profile.token_help') }}</p>
        <label class="mt-2 block space-y-1">
          <span class="text-sm font-medium">{{ t('profile.update_token') }}</span>
          <div class="flex flex-col gap-2 sm:flex-row">
            <input :value="profile.update_token" readonly class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 font-mono text-sm dark:border-slate-700" @focus="($event.target as HTMLInputElement).select()" />
            <button class="btn btn-secondary" type="button" @click="copyToken">{{ t('profile.copy') }}</button>
          </div>
        </label>
        <pre class="mt-3 overflow-x-auto rounded-md bg-slate-50 p-3 font-mono text-xs dark:bg-slate-950">{{ updateUrl }}?hostname=your.host.example&amp;myip=1.2.3.4&amp;token={{ profile.update_token }}</pre>
        <button class="mt-2 rounded-md border border-slate-300 px-2.5 py-1 text-sm font-semibold dark:border-slate-700" type="button" @click="regenToken">{{ t('profile.regen_token') }}</button>
      </section>

      <section class="rounded-lg border border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-900">
        <h2 class="text-sm font-semibold">{{ t('profile.2fa') }}</h2>
        <p class="mt-2 text-sm text-slate-500">{{ t('profile.2fa_help') }}</p>

        <div v-if="profile.totp_enabled" class="mt-2 space-y-4">
          <p><span class="rounded-full bg-emerald-100 px-2.5 py-1 text-xs font-semibold text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200">{{ t('profile.2fa_on') }}</span></p>
          <form class="flex max-w-md flex-col gap-3 sm:flex-row sm:items-end" @submit.prevent="disable2fa">
            <label class="block flex-1 space-y-1">
              <span class="text-sm font-medium">{{ t('auth.totp') }}</span>
              <input v-model="totpCode" required inputmode="numeric" maxlength="8" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 font-mono dark:border-slate-700" autocomplete="one-time-code" />
            </label>
            <button class="btn btn-danger" type="submit">{{ t('profile.2fa_disable') }}</button>
          </form>
        </div>

        <div v-else-if="totpPending" class="mt-2 space-y-4">
          <p class="text-sm">{{ t('profile.2fa_scan') }}</p>
          <img v-if="totpQr" :src="totpQr" alt="TOTP QR" class="h-40 w-40 rounded-md border border-slate-200 bg-white p-2 dark:border-slate-700" />
          <p class="break-all font-mono text-xs text-slate-500">{{ totpPending }}</p>
          <form class="flex max-w-md flex-col gap-3 sm:flex-row sm:items-end" @submit.prevent="confirm2fa">
            <label class="block flex-1 space-y-1">
              <span class="text-sm font-medium">{{ t('auth.totp') }}</span>
              <input v-model="totpCode" required inputmode="numeric" maxlength="8" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 font-mono dark:border-slate-700" autocomplete="one-time-code" />
            </label>
            <button class="btn btn-primary" type="submit">{{ t('profile.2fa_confirm') }}</button>
          </form>
          <button class="text-sm text-slate-500 underline" type="button" @click="cancel2fa">{{ t('common.back') }}</button>
        </div>

        <div v-else class="mt-2">
          <button class="btn btn-primary" type="button" @click="start2fa">{{ t('profile.2fa_enable') }}</button>
        </div>
      </section>
    </template>
  </div>
</template>
