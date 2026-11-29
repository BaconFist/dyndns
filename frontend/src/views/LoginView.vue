<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { login, refreshSession, session } from '../auth'
import { setCsrf } from '../api'
import { getStoredTheme, setStoredTheme, type ThemeMode } from '../theme'
import { setLocale } from '../i18n'

const { t, locale } = useI18n()
const router = useRouter()
const route = useRoute()

const email = ref('')
const password = ref('')
const totp = ref('')
const pendingToken = ref('')
const totpRequired = ref(false)
const error = ref('')
const loading = ref(false)
const theme = ref<ThemeMode>(getStoredTheme())

refreshSession()

async function submit() {
  error.value = ''
  loading.value = true
  try {
    const result = await login(email.value, password.value, totp.value || undefined, pendingToken.value || undefined)
    if (result.csrf) setCsrf(result.csrf)
    if (result.status === 'totp_required') {
      totpRequired.value = true
      pendingToken.value = result.pending_token || ''
      email.value = result.email || email.value
      return
    }
    await refreshSession()
    const raw = typeof route.query.redirect === 'string' ? route.query.redirect : '/'
    // Same-origin relative path only (block //evil.com and scheme tricks)
    const redirect =
      raw.startsWith('/') && !raw.startsWith('//') && !raw.startsWith('/\\') && !/^\/[a-z][a-z0-9+.-]*:/i.test(raw)
        ? raw
        : '/'
    router.replace(redirect)
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('auth.failed')
    totpRequired.value = false
    pendingToken.value = ''
  } finally {
    loading.value = false
  }
}

function cycleTheme() {
  const order: ThemeMode[] = ['system', 'light', 'dark']
  const next = order[(order.indexOf(theme.value) + 1) % order.length]
  theme.value = next
  setStoredTheme(next)
}
</script>

<template>
  <div class="flex min-h-full items-center justify-center px-4 py-8">
    <div class="w-full max-w-sm rounded-lg border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-800 dark:bg-slate-900">
      <div class="mb-4 flex items-center justify-between gap-3">
        <div class="flex items-center gap-2 text-sm font-semibold">
          <span class="inline-block h-2 w-2 rounded-full bg-teal-600 dark:bg-teal-400" />
          {{ session.appName }}
        </div>
        <div class="flex items-center gap-2 text-xs">
          <button class="rounded border border-slate-200 px-2 py-1 dark:border-slate-700" type="button" @click="cycleTheme">{{ t(`theme.${theme}`) }}</button>
          <select
            class="rounded border border-slate-200 bg-transparent px-2 py-1 dark:border-slate-700"
            :value="locale"
            @change="setLocale(($event.target as HTMLSelectElement).value)"
          >
            <option v-for="loc in session.availableLocales" :key="loc" :value="loc">{{ loc.toUpperCase() }}</option>
          </select>
        </div>
      </div>

      <h1 class="text-lg font-semibold tracking-tight">{{ totpRequired ? t('auth.totp') : t('auth.login') }}</h1>
      <p v-if="totpRequired" class="mt-1 text-sm text-slate-500">{{ t('auth.totp_help') }}</p>

      <form class="mt-3 space-y-3" @submit.prevent="submit">
        <label v-if="!totpRequired" class="block space-y-1">
          <span class="text-sm font-medium">{{ t('auth.email') }}</span>
          <input v-model="email" type="email" required class="w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 dark:border-slate-700 dark:bg-slate-950" autocomplete="username" />
        </label>
        <label v-if="!totpRequired" class="block space-y-1">
          <span class="text-sm font-medium">{{ t('auth.password') }}</span>
          <input v-model="password" type="password" required class="w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 dark:border-slate-700 dark:bg-slate-950" autocomplete="current-password" />
        </label>
        <label v-if="totpRequired" class="block space-y-1">
          <span class="text-sm font-medium">{{ t('auth.totp') }}</span>
          <input v-model="totp" inputmode="numeric" maxlength="8" required class="w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 font-mono dark:border-slate-700 dark:bg-slate-950" autocomplete="one-time-code" />
        </label>
        <p v-if="error" class="alert alert-error">{{ error }}</p>
        <button class="btn btn-primary w-full" :class="{ 'btn-busy': loading }" type="submit" :disabled="loading">
          {{ loading ? t('common.loading') : t('auth.login') }}
        </button>
        <p v-if="!totpRequired" class="text-right text-sm">
          <RouterLink class="text-teal-700 hover:underline dark:text-teal-400" to="/forgot-password">
            {{ t('auth.forgot_link') }}
          </RouterLink>
        </p>
      </form>
    </div>
  </div>
</template>
