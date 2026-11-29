import { createI18n } from 'vue-i18n'
import de from './locales/de.json'
import en from './locales/en.json'

const saved = localStorage.getItem('dyndns-locale')
const locale = saved === 'de' || saved === 'en' ? saved : navigator.language.startsWith('de') ? 'de' : 'en'

export const i18n = createI18n({
  legacy: false,
  locale,
  fallbackLocale: 'en',
  messages: { en, de },
})

export function setLocale(locale: string): void {
  // Unknown locales fall back to English UI strings via fallbackLocale
  i18n.global.locale.value = locale as 'en' | 'de'
  localStorage.setItem('dyndns-locale', locale)
}
