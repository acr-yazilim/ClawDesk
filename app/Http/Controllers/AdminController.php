<?php
namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ClientPortal;
use Illuminate\Http\Request;

class AdminController extends Controller
{
    public function dashboard()
    {
        $projects = Project::withCount([
            'todos',
            'todos as open_todos_count' => fn ($q) => $q->whereNotIn('status', ['done', 'closed']),
            'portals',
        ])->orderByDesc('created_at')->get();

        return view('admin.dashboard', compact('projects'));
    }

    public function projectDetail($id)
    {
        $project = Project::with(['portals'])->findOrFail($id);

        $todosQuery = $project->todos()->with(['comments', 'portal']);

        // Filtre
        if (request('status')) {
            $todosQuery->where('status', request('status'));
        }
        if (request('portal_id')) {
            $todosQuery->where('portal_id', request('portal_id'));
        }

        $todos = $todosQuery
            ->orderByRaw("CASE status WHEN 'open' THEN 1 WHEN 'in_progress' THEN 2 WHEN 'review' THEN 3 WHEN 'done' THEN 4 WHEN 'closed' THEN 5 ELSE 0 END")
            ->orderByRaw("CASE priority WHEN 'critical' THEN 1 WHEN 'high' THEN 2 WHEN 'medium' THEN 3 WHEN 'low' THEN 4 ELSE 0 END")
            ->paginate(20);

        $stats = [
            'total'       => $project->todos()->count(),
            'open'        => $project->todos()->where('status', 'open')->count(),
            'in_progress' => $project->todos()->where('status', 'in_progress')->count(),
            'review'      => $project->todos()->where('status', 'review')->count(),
            'done'        => $project->todos()->where('status', 'done')->count(),
            'closed'      => $project->todos()->where('status', 'closed')->count(),
        ];

        return view('admin.project', compact('project', 'todos', 'stats'));
    }

    public function createPortal(Request $request, $projectId)
    {
        $project = Project::findOrFail($projectId);

        $request->validate(['name' => 'required|string|max:100']);

        $portal = $project->portals()->create([
            'name' => $request->input('name'),
        ]);

        return redirect()->back()->with('success', "'{$portal->name}' portalı oluşturuldu. Token: {$portal->token}");
    }

    public function deletePortal($portalId)
    {
        $portal = ClientPortal::findOrFail($portalId);
        $name = $portal->name;
        $portal->delete();
        return redirect()->back()->with('success', "'{$name}' portalı silindi.");
    }

    public function updateTodoStatus(Request $request, $todoId)
    {
        $todo = \App\Models\Todo::findOrFail($todoId);
        $request->validate(['status' => 'required|in:open,in_progress,review,done,closed']);
        $todo->update(['status' => $request->input('status')]);
        return redirect()->back()->with('success', 'Durum güncellendi.');
    }
}
