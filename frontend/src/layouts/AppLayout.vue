<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter, RouterLink, RouterView } from 'vue-router'
import { session, logout } from '../auth'
import { getStoredTheme, setStoredTheme, type ThemeMode } from '../theme'
import { setLocale } from '../i18n'

const { t, locale } = useI18n()
const router = useRouter()
const theme = ref<ThemeMode>(getStoredTheme())
const open = ref(false)

const links = computed(() => {
  const items: { to: string; label: string; group: string }[] = [
    { to: '/', label: t('nav.dashboard'), group: 'work' },
    { to: '/domains', label: t('nav.domains'), group: 'work' },
    { to: '/logs', label: t('nav.logs'), group: 'work' },
  ]
  if (session.user?.role === 'admin') {
    items.push(
      { to: '/users', label: t('nav.users'), group: 'admin' },
      { to: '/settings', label: t('nav.settings'), group: 'admin' },
    )
  }
  items.push(
    { to: '/profile', label: t('nav.profile'), group: 'account' },
    { to: '/docs', label: t('nav.docs'), group: 'info' },
    { to: '/licenses', label: t('nav.licenses'), group: 'info' },
  )
  return items
})

async function onLogout() {
  await logout()
  router.push({ name: 'login' })
}

function cycleTheme() {
  const order: ThemeMode[] = ['system', 'light', 'dark']
  const next = order[(order.indexOf(theme.value) + 1) % order.length]
  theme.value = next
  setStoredTheme(next)
}

function onLocaleChange(event: Event) {
  const value = (event.target as HTMLSelectElement).value
  setLocale(value)
}
</script>

<template>
  <div class="min-h-full lg:flex">
    <aside class="border-b border-slate-200 bg-white/90 backdrop-blur dark:border-slate-800 dark:bg-slate-900/90 lg:sticky lg:top-0 lg:h-screen lg:w-48 lg:shrink-0 lg:overflow-y-auto lg:border-b-0 lg:border-r">
      <div class="flex items-center justify-between gap-2 px-3 py-2.5">
        <RouterLink to="/" class="flex items-center gap-1.5 text-sm font-semibold tracking-tight">
          <span class="inline-block h-2 w-2 rounded-full bg-teal-600 dark:bg-teal-400" />
          <span>{{ session.appName }}</span>
        </RouterLink>
        <button
          class="rounded border border-slate-200 px-1.5 py-0.5 text-xs dark:border-slate-700 lg:hidden"
          type="button"
          @click="open = !open"
        >
          Menu
        </button>
      </div>
      <nav class="space-y-0.5 px-2 pb-3" :class="open ? 'block' : 'hidden lg:block'">
        <template v-for="(link, index) in links" :key="link.to">
          <div
            v-if="index > 0 && links[index - 1].group !== link.group"
            class="my-2 border-t border-slate-200 dark:border-slate-800"
          />
          <RouterLink
            :to="link.to"
            class="block rounded px-2 py-1.5 text-sm font-medium text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800"
            :active-class="link.to === '/' ? '' : '!bg-teal-50 !text-teal-800 dark:!bg-teal-950/50 dark:!text-teal-200'"
            exact-active-class="!bg-teal-50 !text-teal-800 dark:!bg-teal-950/50 dark:!text-teal-200"
            @click="open = false"
          >
            {{ link.label }}
          </RouterLink>
        </template>
        <div class="mt-2 space-y-1 border-t border-slate-200 pt-2 dark:border-slate-800">
          <button class="btn btn-ghost w-full justify-start" type="button" @click="cycleTheme">
            {{ t('nav.theme') }}: {{ t(`theme.${theme}`) }}
          </button>
          <label class="block px-2 py-0.5 text-sm">
            <span class="mb-0.5 block text-xs text-slate-500">{{ t('nav.language') }}</span>
            <select
              class="w-full rounded border border-slate-200 bg-transparent px-1.5 py-1 text-sm dark:border-slate-700"
              :value="locale"
              @change="onLocaleChange"
            >
              <option v-for="loc in session.availableLocales" :key="loc" :value="loc">{{ loc.toUpperCase() }}</option>
            </select>
          </label>
          <div class="truncate px-2 py-1 text-xs text-slate-500">{{ session.user?.email }}</div>
          <button class="btn btn-danger w-full justify-start" type="button" @click="onLogout">
            {{ t('nav.logout') }}
          </button>
        </div>
      </nav>
    </aside>
    <main class="min-w-0 flex-1 px-3 py-3 sm:px-5 sm:py-4">
      <RouterView />
    </main>
  </div>
</template>
