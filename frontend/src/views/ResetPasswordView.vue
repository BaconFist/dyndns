<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, RouterLink } from 'vue-router'
import { api } from '../api'

const { t } = useI18n()
const route = useRoute()
const password = ref('')
const message = ref('')
const error = ref('')
const loading = ref(false)

async function submit() {
  message.value = ''
  error.value = ''
  loading.value = true
  try {
    const data = await api.post<{ message?: string }>('/api/reset-password', {
      token: typeof route.query.token === 'string' ? route.query.token : '',
      password: password.value,
    })
    message.value = data.message || t('auth.reset_ok')
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <div class="flex min-h-full items-center justify-center px-4 py-8">
    <div class="w-full max-w-sm rounded-lg border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-800 dark:bg-slate-900">
      <h1 class="text-lg font-semibold tracking-tight">{{ t('auth.reset_title') }}</h1>
      <p class="mt-1 text-sm text-slate-500">{{ t('auth.reset_lede') }}</p>
      <form class="mt-4 space-y-3" @submit.prevent="submit">
        <label class="block space-y-1">
          <span class="text-sm font-medium">{{ t('auth.new_password') }}</span>
          <input v-model="password" type="password" required minlength="8" class="w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 dark:border-slate-700 dark:bg-slate-950" />
        </label>
        <p v-if="error" class="alert alert-error">{{ error }}</p>
        <p v-if="message" class="alert alert-ok">{{ message }}</p>
        <button class="btn btn-primary w-full" :disabled="loading">{{ loading ? t('common.loading') : t('auth.save_password') }}</button>
      </form>
      <p class="mt-3 text-sm"><RouterLink class="text-teal-700 hover:underline dark:text-teal-400" to="/login">{{ t('auth.back_login') }}</RouterLink></p>
    </div>
  </div>
</template>
