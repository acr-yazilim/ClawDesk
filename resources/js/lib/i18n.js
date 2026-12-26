import { ref } from 'vue'
import en from './locales/en.js'
import tr from './locales/tr.js'

export const STORAGE_KEY = 'acr_claw_locale'
export const SUPPORTED_LOCALES = Object.freeze(['en', 'tr'])
export const MESSAGES = Object.freeze({ en, tr })

function readInitialLocale() {
    if (typeof window === 'undefined') return 'en'
    try {
        const saved = window.localStorage?.getItem(STORAGE_KEY)
        if (saved && SUPPORTED_LOCALES.includes(saved)) return saved
    } catch {
        // Ignore storage errors (private mode, restricted iframe, etc.)
    }
    return 'en'
}

function applyDocumentLang(code) {
    if (typeof document !== 'undefined' && document.documentElement) {
        document.documentElement.lang = code
    }
}

export const locale = ref(readInitialLocale())
applyDocumentLang(locale.value)

export function setLocale(code) {
    if (!SUPPORTED_LOCALES.includes(code)) return locale.value
    locale.value = code
    applyDocumentLang(code)
    if (typeof window !== 'undefined') {
        try {
            window.localStorage?.setItem(STORAGE_KEY, code)
        } catch {
            // Ignore storage errors
        }
    }
    return code
}

export function toggleLocale() {
    return setLocale(locale.value === 'en' ? 'tr' : 'en')
}

export function translate(key, params = {}, code = locale.value) {
    const dict = MESSAGES[code] || MESSAGES.en
    const template = Object.prototype.hasOwnProperty.call(dict, key)
        ? dict[key]
        : (Object.prototype.hasOwnProperty.call(MESSAGES.en, key) ? MESSAGES.en[key] : key)
    if (!params || typeof params !== 'object') return template
    return String(template).replace(/\{(\w+)\}/g, (match, name) => (
        Object.prototype.hasOwnProperty.call(params, name) ? String(params[name]) : match
    ))
}

export function useI18n() {
    return {
        locale,
        setLocale,
        toggleLocale,
        t: (key, params) => translate(key, params, locale.value),
    }
}
