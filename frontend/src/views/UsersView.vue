<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api } from '../api'

type UserRow = {
  id: number
  email: string
  display_name: string
  role: string
  locale: string
  is_active: boolean
}

const { t } = useI18n()
const users = ref<UserRow[]>([])
const locales = ref<string[]>(['en', 'de'])
const error = ref('')
const message = ref('')
const form = reactive({
  email: '',
  password: '',
  display_name: '',
  role: 'user',
  locale: 'en',
})

async function load() {
  const data = await api.get<{ users: UserRow[]; locales: string[] }>('/api/users')
  users.value = data.users
  locales.value = data.locales || locales.value
}

async function createUser() {
  error.value = ''
  message.value = ''
  try {
    await api.post('/api/users', { ...form })
    form.email = ''
    form.password = ''
    form.display_name = ''
    message.value = t('user.created')
    await load()
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  }
}

async function toggleActive(user: UserRow) {
  error.value = ''
  try {
    await api.post(`/api/users/${user.id}`, {
      email: user.email,
      display_name: user.display_name,
      role: user.role,
      locale: user.locale,
      is_active: !user.is_active,
    })
    await load()
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  }
}

async function removeUser(user: UserRow) {
  if (!confirm(t('user.confirm_delete'))) return
  error.value = ''
  try {
    await api.del(`/api/users/${user.id}`)
    await load()
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  }
}

onMounted(async () => {
  try {
    await load()
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('common.error')
  }
})
</script>

<template>
  <div class="space-y-4">
    <header>
      <h1 class="text-xl font-semibold tracking-tight">{{ t('nav.users') }}</h1>
      <p class="mt-0.5 text-sm text-slate-600 dark:text-slate-400">{{ t('user.lede') }}</p>
    </header>

    <p v-if="error" class="alert alert-error">{{ error }}</p>
    <p v-if="message" class="alert alert-ok">{{ message }}</p>

    <section class="rounded-lg border border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-900">
      <h2 class="text-sm font-semibold">{{ t('user.create') }}</h2>
      <form class="mt-2 grid gap-2 md:grid-cols-2" @submit.prevent="createUser">
        <label class="block space-y-1">
          <span class="text-sm font-medium">{{ t('auth.email') }}</span>
          <input v-model="form.email" type="email" required class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 dark:border-slate-700" />
        </label>
        <label class="block space-y-1">
          <span class="text-sm font-medium">{{ t('auth.password') }}</span>
          <input v-model="form.password" type="password" minlength="8" required class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 dark:border-slate-700" />
        </label>
        <label class="block space-y-1">
          <span class="text-sm font-medium">{{ t('user.display_name') }}</span>
          <input v-model="form.display_name" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 dark:border-slate-700" />
        </label>
        <label class="block space-y-1">
          <span class="text-sm font-medium">{{ t('user.role') }}</span>
          <select v-model="form.role" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 dark:border-slate-700">
            <option value="user">user</option>
            <option value="admin">admin</option>
          </select>
        </label>
        <label class="block space-y-1">
          <span class="text-sm font-medium">{{ t('nav.language') }}</span>
          <select v-model="form.locale" class="w-full rounded-md border border-slate-300 bg-transparent px-2.5 py-1.5 dark:border-slate-700">
            <option v-for="loc in locales" :key="loc" :value="loc">{{ loc.toUpperCase() }}</option>
          </select>
        </label>
        <div class="md:col-span-2">
          <button class="btn btn-primary" type="submit">{{ t('user.create') }}</button>
        </div>
      </form>
    </section>

    <section class="overflow-hidden rounded-lg border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
      <table class="min-w-full text-sm">
        <thead class="bg-slate-50 text-left text-slate-500 dark:bg-slate-950/60">
          <tr>
            <th class="px-2.5 py-1">{{ t('auth.email') }}</th>
            <th class="px-2.5 py-1">{{ t('user.role') }}</th>
            <th class="px-2.5 py-1">{{ t('common.active') }}</th>
            <th class="px-2.5 py-1"></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="u in users" :key="u.id" class="border-t border-slate-100 dark:border-slate-800">
            <td class="px-2.5 py-1">
              <div class="font-medium">{{ u.email }}</div>
              <div class="text-xs text-slate-500">{{ u.display_name || '—' }}</div>
            </td>
            <td class="px-2.5 py-1 font-mono">{{ u.role }}</td>
            <td class="px-2.5 py-1">
              <button class="text-sm underline" type="button" @click="toggleActive(u)">
                {{ u.is_active ? t('common.active') : t('common.disabled') }}
              </button>
            </td>
            <td class="px-2.5 py-1 text-right">
              <button
                v-if="u.role !== 'admin'"
                class="btn btn-danger"
                type="button"
                @click="removeUser(u)"
              >{{ t('domain.delete') }}</button>
              <span v-else class="text-xs text-slate-400">{{ t('user.admin_no_delete') }}</span>
            </td>
          </tr>
        </tbody>
      </table>
    </section>
  </div>
</template>
