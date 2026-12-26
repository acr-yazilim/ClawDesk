// Panel top navigation items (pure helper tested with node --test).
// Feature-flagged screens (Schedules, AI & MCP) only appear when enabled in /api/admin/user `features`.

const BAGLAR = [
    { to: '/admin', ad: 'Projects', key: 'nav.projects', secili: (yol) => yol === '/admin' || yol.startsWith('/admin/projects') },
    { to: '/admin/schedules', ad: 'Schedules', key: 'nav.schedules', bayrak: 'schedules', secili: (yol) => yol.startsWith('/admin/schedules') },
    { to: '/admin/ai', ad: 'AI & MCP', key: 'nav.ai', bayrak: 'ai', secili: (yol) => yol.startsWith('/admin/ai') },
    { to: '/admin/settings', ad: 'Notifications', key: 'nav.notifications', secili: (yol) => yol.startsWith('/admin/settings') },
]

/** Visible navigation links: [{ to, ad, key, secili }]. */
export function panelBaglari(yol = '', ozellikler = {}) {
    const f = ozellikler && typeof ozellikler === 'object' ? ozellikler : {}
    return BAGLAR
        .filter((b) => !b.bayrak || f[b.bayrak] === true)
        .map((b) => ({ to: b.to, ad: b.ad, key: b.key, secili: b.secili(String(yol)) }))
}
