// Pure validation and error mapping helpers for login/register forms (EN/TR).
import { translate } from './i18n.js'

export const SIFRE_EN_AZ = 6

function fieldErrors(data) {
    const e = data?.errors
    if (!e || typeof e !== 'object') return null
    const lines = Object.values(e).flat().filter((x) => typeof x === 'string' && x.trim())
    return lines.length ? lines.join(' ') : null
}

export function girisHatasi(err, code) {
    const status = err?.response?.status
    if (status === 401) return translate('auth.errWrongCreds', {}, code)
    if (status === 429) return translate('auth.errRateLimit', {}, code)
    if (status === 422) return fieldErrors(err.response.data) ?? translate('auth.errCheckFields', {}, code)
    if (!err?.response) return translate('auth.errNetwork', {}, code)
    return translate('auth.errGeneric', {}, code)
}

export function kayitHatasi(err, code) {
    const status = err?.response?.status
    if (status === 403) return translate('auth.errRegDisabled', {}, code)
    if (status === 429) return translate('auth.errRateLimit', {}, code)
    const fields = fieldErrors(err?.response?.data)
    if (fields) return fields
    if (!err?.response) return translate('auth.errNetwork', {}, code)
    return translate('auth.errGeneric', {}, code)
}

export function kayitOnDenetim({ sifre = '', tekrar = '' } = {}, code) {
    if (sifre.length < SIFRE_EN_AZ) return translate('auth.errMinLen', { min: SIFRE_EN_AZ }, code)
    if (sifre !== tekrar) return translate('auth.errMismatch', {}, code)
    return null
}
