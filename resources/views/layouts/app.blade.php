<!DOCTYPE html>
<html lang="tr" class="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'ClawDesk')</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>
        body { font-family: 'Inter', system-ui, sans-serif; }
        .glass { background: rgba(255,255,255,0.05); backdrop-filter: blur(12px); border: 1px solid rgba(255,255,255,0.08); }
        .glass-hover:hover { background: rgba(255,255,255,0.08); transform: translateY(-2px); transition: all 0.2s; }
        .badge { padding: 2px 10px; border-radius: 9999px; font-size: 0.75rem; font-weight: 600; display: inline-block; }
        .badge-open { background: #475569; color: #e2e8f0; }
        .badge-in_progress { background: #1d4ed8; color: #bfdbfe; }
        .badge-review { background: #a16207; color: #fef3c7; }
        .badge-done { background: #15803d; color: #bbf7d0; }
        .badge-closed { background: #374151; color: #9ca3af; }
        .badge-low { background: #15803d20; color: #4ade80; border: 1px solid #15803d; }
        .badge-medium { background: #1d4ed820; color: #60a5fa; border: 1px solid #1d4ed8; }
        .badge-high { background: #ea580c20; color: #fb923c; border: 1px solid #ea580c; }
        .badge-critical { background: #dc262620; color: #f87171; border: 1px solid #dc2626; }
        .btn { padding: 8px 20px; border-radius: 8px; font-weight: 600; font-size: 0.875rem; cursor: pointer; transition: all 0.15s; display: inline-flex; align-items: center; gap: 6px; }
        .btn-primary { background: linear-gradient(135deg, #6366f1, #8b5cf6); color: white; border: none; }
        .btn-primary:hover { background: linear-gradient(135deg, #4f46e5, #7c3aed); }
        .btn-danger { background: #dc262615; color: #f87171; border: 1px solid #dc262650; }
        .btn-danger:hover { background: #dc262630; }
        .btn-ghost { background: transparent; color: #94a3b8; border: 1px solid #334155; }
        .btn-ghost:hover { background: #1e293b; color: white; }
        .stat-card { text-align: center; padding: 16px; border-radius: 12px; }
        .input { background: #0f172a; border: 1px solid #334155; border-radius: 8px; padding: 10px 14px; color: white; width: 100%; font-size: 0.875rem; }
        .input:focus { outline: none; border-color: #6366f1; box-shadow: 0 0 0 3px rgba(99,102,241,0.15); }
        .fade-in { animation: fadeIn 0.3s ease; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: translateY(0); } }
    </style>
</head>
<body class="bg-[#0a0e1a] text-gray-200 min-h-screen">
    {{-- Navbar --}}
    <nav class="border-b border-white/5 bg-[#0d1117]/80 backdrop-blur-lg sticky top-0 z-50">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 py-4 flex items-center justify-between">
            <a href="{{ route('admin.dashboard') }}" class="flex items-center gap-3">
                <div class="w-8 h-8 rounded-lg bg-gradient-to-br from-indigo-500 to-purple-600 flex items-center justify-center text-white font-bold text-sm">🤖</div>
                <span class="font-bold text-lg text-white">ClawDesk</span>
                <span class="text-xs text-gray-500 hidden sm:inline">Autonomous Development</span>
            </a>
            @hasSection('nav-right')
                @yield('nav-right')
            @endif
        </div>
    </nav>

    {{-- Flash Messages --}}
    @if(session('success'))
        <div class="max-w-7xl mx-auto px-4 sm:px-6 mt-4">
            <div class="glass rounded-xl p-4 text-green-400 border-green-500/20 flex items-center gap-2 fade-in">
                <span>✅</span> {{ session('success') }}
            </div>
        </div>
    @endif

    {{-- Content --}}
    <main class="max-w-7xl mx-auto px-4 sm:px-6 py-6">
        @yield('content')
    </main>
</body>
</html>
