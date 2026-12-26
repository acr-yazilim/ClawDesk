<?php
namespace Database\Seeders;

use App\Models\AgentDefinition;
use App\Models\Project;
use Illuminate\Database\Seeder;

class ProjectSeeder extends Seeder
{
    public function run(): void
    {
        // İlk proje oluştur (api_key ve client_key otomatik üretilir)
        $project = Project::firstOrCreate(
            ['name' => 'ACR-Claw'],
            [
                'description' => 'Otonom AI Geliştirme Sistemi',
                'status' => 'active',
                'requires_approval' => false,
            ]
        );

        // 6 Agent Tanımı
        $agents = [
            ['slug' => 'designer',  'name' => 'Sistem Tasarımcısı',       'description' => 'Todo alır, mimari plan yazar. Dosya yapısını, DB şemasını ve API tasarımını planlar.',  'can_assign_to' => ['reviewer']],
            ['slug' => 'reviewer',  'name' => 'Tasarım Değerlendirici',   'description' => 'Tasarımcının planını inceler, artı/eksi listesi çıkarır.',                              'can_assign_to' => ['approver', 'designer']],
            ['slug' => 'approver',  'name' => 'Onay Ajanı',              'description' => 'Designer + Reviewer çıktısını değerlendirir. Onay verir veya geri gönderir.',              'can_assign_to' => ['developer', 'designer']],
            ['slug' => 'developer', 'name' => 'Yazılımcı',               'description' => 'Onaylanmış planı uygular. Kod yazar, test çalıştırır.',                                    'can_assign_to' => ['deployer']],
            ['slug' => 'deployer',  'name' => 'Deploy Eden',             'description' => 'Deploy workflow çalıştırır. Hata varsa Developer\'a geri gönderir.',                        'can_assign_to' => ['tester', 'developer']],
            ['slug' => 'tester',    'name' => 'Test Eden',               'description' => 'Deploy edilen sistemi doğrular. Bug bulursa yeni todo oluşturur.',                          'can_assign_to' => ['developer']],
        ];

        foreach ($agents as $agent) {
            AgentDefinition::updateOrCreate(
                ['slug' => $agent['slug']],
                $agent
            );
        }

        $this->command->info("Proje: {$project->name} (API Key: {$project->api_key})");
        $this->command->info("6 agent tanımı oluşturuldu.");
    }
}
