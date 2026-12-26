@extends('layouts.app')
@section('title', $project->name . ' — ClawDesk')

@section('nav-right')
<a href="{{ route('admin.dashboard') }}" class="btn btn-ghost text-sm">← Projeler</a>
@endsection

@section('content')
<div class="space-y-8 fade-in">
    {{-- Project Header --}}
    <div class="glass rounded-2xl p-6">
        <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
            <div>
                <h1 class="text-2xl font-bold text-white">{{ $project->name }}</h1>
                <p class="text-gray-500 mt-1">{{ $project->description }}</p>
            </div>
            <div class="flex gap-2 flex-wrap">
                <code class="bg-[#1e293b] px-3 py-1 rounded text-[11px] text-gray-400">API: {{ $project->api_key }}</code>
                <code class="bg-[#1e293b] px-3 py-1 rounded text-[11px] text-gray-400">Client: {{ $project->client_key }}</code>
            </div>
        </div>

        {{-- Stats Row --}}
        <div class="grid grid-cols-3 sm:grid-cols-6 gap-3 mt-5">
            <div class="stat-card bg-[#1e293b]/50"><span class="text-xl font-bold text-white">{{ $stats['total'] }}</span><div class="text-xs text-gray-500 mt-1">Toplam</div></div>
            <div class="stat-card bg-slate-500/10"><span class="text-xl font-bold text-slate-400">{{ $stats['open'] }}</span><div class="text-xs text-gray-500 mt-1">Açık</div></div>
            <div class="stat-card bg-blue-500/10"><span class="text-xl font-bold text-blue-400">{{ $stats['in_progress'] }}</span><div class="text-xs text-gray-500 mt-1">Devam</div></div>
            <div class="stat-card bg-yellow-500/10"><span class="text-xl font-bold text-yellow-400">{{ $stats['review'] }}</span><div class="text-xs text-gray-500 mt-1">İnceleme</div></div>
            <div class="stat-card bg-green-500/10"><span class="text-xl font-bold text-green-400">{{ $stats['done'] }}</span><div class="text-xs text-gray-500 mt-1">Tamamlandı</div></div>
            <div class="stat-card bg-gray-500/10"><span class="text-xl font-bold text-gray-400">{{ $stats['closed'] }}</span><div class="text-xs text-gray-500 mt-1">Kapatıldı</div></div>
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        {{-- Todos (2/3) --}}
        <div class="lg:col-span-2 space-y-4">
            <div class="flex items-center justify-between">
                <h2 class="text-lg font-semibold text-white">Görevler</h2>
                {{-- Status Filter --}}
                <div class="flex gap-1">
                    <a href="{{ route('admin.project', $project->id) }}" class="btn btn-ghost text-xs {{ !request('status') ? 'bg-indigo-500/20 text-indigo-400 border-indigo-500/50' : '' }}">Tümü</a>
                    @foreach(['open','in_progress','review','done'] as $s)
                    <a href="{{ route('admin.project', ['id' => $project->id, 'status' => $s]) }}" class="btn btn-ghost text-xs {{ request('status') === $s ? 'bg-indigo-500/20 text-indigo-400 border-indigo-500/50' : '' }}">{{ ucfirst(str_replace('_', ' ', $s)) }}</a>
                    @endforeach
                </div>
            </div>

            @forelse($todos as $todo)
            <div class="glass rounded-xl p-5 fade-in">
                <div class="flex items-start justify-between gap-3">
                    <div class="flex-1 min-w-0">
                        <div class="flex items-center gap-2 flex-wrap mb-2">
                            <span class="badge badge-{{ $todo->status }}">{{ $todo->statusLabel() }}</span>
                            <span class="badge badge-{{ $todo->priority }}">{{ $todo->priorityLabel() }}</span>
                            @if($todo->assigned_agent)
                            <span class="text-xs text-gray-500">🤖 {{ $todo->assigned_agent }}</span>
                            @endif
                            @if($todo->portal)
                            <span class="text-xs text-indigo-400">📌 {{ $todo->portal->name }}</span>
                            @endif
                        </div>
                        <h3 class="text-white font-medium">{{ $todo->title }}</h3>
                        @if($todo->description)
                        <p class="text-gray-500 text-sm mt-1">{{ Str::limit($todo->description, 120) }}</p>
                        @endif
                    </div>

                    {{-- Status Quick Change --}}
                    <form method="POST" action="{{ route('admin.todos.status', $todo->id) }}" class="shrink-0">
                        @csrf
                        <select name="status" onchange="this.form.submit()" class="input text-xs py-1 px-2 w-auto">
                            @foreach(['open','in_progress','review','done','closed'] as $s)
                            <option value="{{ $s }}" {{ $todo->status === $s ? 'selected' : '' }}>{{ ucfirst(str_replace('_', ' ', $s)) }}</option>
                            @endforeach
                        </select>
                    </form>
                </div>

                {{-- Comments --}}
                @if($todo->comments->count())
                <div class="mt-3 pt-3 border-t border-white/5 space-y-2">
                    @foreach($todo->comments->take(3) as $comment)
                    <div class="text-xs text-gray-500">
                        <span class="text-gray-400 font-medium">{{ $comment->author }}</span>
                        <span class="mx-1">·</span>
                        {{ Str::limit($comment->body, 80) }}
                    </div>
                    @endforeach
                </div>
                @endif

                <div class="mt-2 text-[11px] text-gray-600">{{ $todo->created_at->diffForHumans() }}</div>
            </div>
            @empty
            <div class="text-center py-16 text-gray-600">
                <div class="text-4xl mb-3">📋</div>
                <p>Bu filtrede görev yok</p>
            </div>
            @endforelse

            {{ $todos->appends(request()->query())->links() }}
        </div>

        {{-- Portals Sidebar (1/3) --}}
        <div class="space-y-4">
            <h2 class="text-lg font-semibold text-white">Client Portalları</h2>

            {{-- Ana Portal --}}
            <div class="glass rounded-xl p-4">
                <div class="flex items-center justify-between mb-2">
                    <span class="text-sm font-medium text-white">🌐 Ana Portal</span>
                    <span class="badge badge-done">Aktif</span>
                </div>
                <div class="text-xs text-gray-500 mb-2">Tüm todoları gösterir</div>
                <a href="{{ route('portal.show', $project->client_key) }}" target="_blank"
                   class="text-xs text-indigo-400 hover:text-indigo-300 break-all">
                    /portal/{{ Str::limit($project->client_key, 16) }}
                </a>
            </div>

            {{-- Child Portals --}}
            @foreach($project->portals as $portal)
            <div class="glass rounded-xl p-4 fade-in">
                <div class="flex items-center justify-between mb-2">
                    <span class="text-sm font-medium text-white">👤 {{ $portal->name }}</span>
                    <form method="POST" action="{{ route('admin.portals.destroy', $portal->id) }}" onsubmit="return confirm('Silmek istediğinize emin misiniz?')">
                        @csrf @method('DELETE')
                        <button class="text-red-400 hover:text-red-300 text-xs">✕</button>
                    </form>
                </div>
                <div class="text-xs text-gray-500 mb-1">{{ $portal->todos()->count() }} görev</div>
                <a href="{{ route('portal.child', ['clientKey' => $project->client_key, 'portalToken' => $portal->token]) }}" target="_blank"
                   class="text-xs text-indigo-400 hover:text-indigo-300 break-all">
                    /portal/.../p/{{ Str::limit($portal->token, 12) }}
                </a>
                <div class="mt-1">
                    <code class="text-[10px] bg-[#1e293b] px-2 py-0.5 rounded text-gray-500">{{ $portal->token }}</code>
                </div>
            </div>
            @endforeach

            {{-- Add Portal Form --}}
            <form method="POST" action="{{ route('admin.portals.store', $project->id) }}" class="glass rounded-xl p-4 space-y-3">
                @csrf
                <h3 class="text-sm font-medium text-white">➕ Yeni Portal</h3>
                <input type="text" name="name" placeholder="Müşteri / Kişi adı" required class="input">
                <button type="submit" class="btn btn-primary w-full justify-center">Portal Oluştur</button>
            </form>
        </div>
    </div>
</div>
@endsection
