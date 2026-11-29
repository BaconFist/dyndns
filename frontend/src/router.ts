import { createRouter, createWebHistory } from 'vue-router'
import { session, refreshSession } from './auth'

const router = createRouter({
  history: createWebHistory('/ui/'),
  routes: [
    {
      path: '/login',
      name: 'login',
      component: () => import('./views/LoginView.vue'),
      meta: { guest: true },
    },
    {
      path: '/forgot-password',
      name: 'forgot-password',
      component: () => import('./views/ForgotPasswordView.vue'),
      meta: { guest: true },
    },
    {
      path: '/reset-password',
      name: 'reset-password',
      component: () => import('./views/ResetPasswordView.vue'),
      meta: { guest: true },
    },
    {
      path: '/',
      component: () => import('./layouts/AppLayout.vue'),
      meta: { auth: true },
      children: [
        { path: '', name: 'dashboard', component: () => import('./views/DashboardView.vue') },
        { path: 'domains', name: 'domains', component: () => import('./views/DomainsView.vue') },
        { path: 'domains/:id', name: 'domain', component: () => import('./views/DomainDetailView.vue') },
        { path: 'profile', name: 'profile', component: () => import('./views/ProfileView.vue') },
        { path: 'logs', name: 'logs', component: () => import('./views/LogsView.vue') },
        { path: 'licenses', name: 'licenses', component: () => import('./views/LicensesView.vue') },
        { path: 'docs/:slug?', name: 'docs', component: () => import('./views/DocsView.vue') },
        { path: 'users', name: 'users', component: () => import('./views/UsersView.vue'), meta: { admin: true } },
        { path: 'settings', name: 'settings', component: () => import('./views/SettingsView.vue'), meta: { admin: true } },
      ],
    },
  ],
})

router.beforeEach(async (to) => {
  if (!session.ready) {
    await refreshSession()
  }
  if (to.meta.auth && !session.user) {
    return { name: 'login', query: { redirect: to.fullPath } }
  }
  if (to.meta.guest && session.user) {
    return { name: 'dashboard' }
  }
  if (to.meta.admin && session.user?.role !== 'admin') {
    return { name: 'dashboard' }
  }
  return true
})

export { router }
