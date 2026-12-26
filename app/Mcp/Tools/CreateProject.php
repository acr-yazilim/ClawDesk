<?php

namespace App\Mcp\Tools;

use App\Services\Projects\ProjectCreator;
use App\Services\Projects\ProjectLimitException;
use App\Models\AiKey;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('create_project')]
#[Description('Creates a new ACR-Claw project owned by the key owner (same rules as the panel, including the free-plan limit). Returns the project id. The runner API key is NOT returned: the owner copies it from the panel. Requires scope projects.write.')]
#[IsReadOnly(false)] #[IsDestructive(false)] #[IsIdempotent(false)] #[IsOpenWorld(false)]
class CreateProject extends ClawTool
{
    protected string $scope = 'projects.write';

    protected function run(Request $request, AiKey $key): Response|ResponseFactory
    {
        $v = $request->validate(['name' => 'required|string|max:255']);
        try {
            $p = app(ProjectCreator::class)->create($key->user, trim($v['name']));
        } catch (ProjectLimitException $e) {
            return Response::error($e->getMessage());
        }

        return Response::structured([
            'id' => $p->id, 'name' => $p->name,
            'note' => 'Proje açıldı. Runner anahtarı yalnız panelde görünür; sahibi runner ayarına panelden ekler.',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['name' => $schema->string()->description('Project name.')->required()];
    }
}
