@extends('layouts.app')
@section('title', 'ClawDesk — Admin Dashboard')

@section('content')
<div class="space-y-8 fade-in">
    {{-- Header --}}
    <div class="flex items-center justify-between">
        <div>
            <h1 class="text-3xl font-bold text-white">Projeler</h1>
            <p class="text-gray-500 mt-1">{{ $projects->count() }} proje</p>
        </div>
    </div>

    {{-- Project Grid --}}
    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5">
        @forelse($projects as $project)
        <a href="{{ route('admin.project', $project->id) }}"
           class="glass rounded-2xl p-6 glass-hover cursor-pointer block">
            <div class="flex items-start justify-between mb-4">
                <div>
                    <h3 class="text-lg font-semibold text-white">{{ $project->name }}</h3>
                    <p class="text-gray-500 text-sm mt-1">{{ Str::limit($project->description, 60) }}</p>
                </div>
                <span class="badge badge-{{ $project->status === 'active' ? 'done' : 'closed' }}">
                    {{ $project->status }}
                </span>
            </div>

            {{-- Stats --}}
            <div class="grid grid-cols-3 gap-3 mt-4">
                <div class="stat-card bg-[#1e293b]/50 rounded-lg">
                    <div class="text-2xl font-bold text-white">{{ $project->todos_count }}</div>
                    <div class="text-xs text-gray-500">Toplam</div>
                </div>
                <div class="stat-card bg-orange-500/10 rounded-lg">
                    <div class="text-2xl font-bold text-orange-400">{{ $project->open_todos_count }}</div>
                    <div class="text-xs text-gray-500">Açık</div>
                </div>
                <div class="stat-card bg-indigo-500/10 rounded-lg">
                    <div class="text-2xl font-bold text-indigo-400">{{ $project->portals_count }}</div>
                    <div class="text-xs text-gray-500">Portal</div>
                </div>
            </div>

            {{-- Keys --}}
            <div class="mt-4 pt-3 border-t border-white/5 space-y-1">
                <div class="flex items-center gap-2 text-xs text-gray-600">
                    <span class="text-gray-500">API:</span>
                    <code class="bg-[#1e293b] px-2 py-0.5 rounded text-gray-400 text-[10px]">{{ Str::limit($project->api_key, 20) }}</code>
                </div>
                <div class="flex items-center gap-2 text-xs text-gray-600">
                    <span class="text-gray-500">Client:</span>
                    <code class="bg-[#1e293b] px-2 py-0.5 rounded text-gray-400 text-[10px]">{{ Str::limit($project->client_key, 20) }}</code>
                </div>
            </div>
        </a>
        @empty
        <div class="col-span-3 text-center py-20 text-gray-600">
            <div class="text-4xl mb-3">📭</div>
            <p>Henüz proje yok</p>
        </div>
        @endforelse
    </div>
</div>
@endsection
