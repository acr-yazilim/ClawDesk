<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * MySQL/MariaDB'nin FIELD() fonksiyonu sqlite'ta yoktur. Admin proje ucu
 * (AdminApiController::project) sıralamayı FIELD ile yapar; testler asıl
 * harness'ta (MariaDB) koşar ama CI hâlâ sqlite ile koştuğu için aynı
 * semantikte bir shim gerekir (0 = listede yok — MySQL ile birebir).
 *
 * Not: kalıp tests/Feature/PortalTodoOrderingTest.php içinde doğdu; buraya
 * ortak trait olarak alındı ki yeni testler kopyalamak zorunda kalmasın.
 */
trait RegistersSqliteFieldFunction
{
    protected function registerSqliteFieldFunction(): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite') {
            return;
        }

        $pdo = $connection->getPdo();
        $impl = function ($value, ...$list) {
            $index = array_search((string) $value, array_map('strval', $list), true);
            return $index === false ? 0 : $index + 1;
        };

        if (method_exists($pdo, 'createFunction')) {
            $pdo->createFunction('FIELD', $impl, -1); // PHP 8.4+ Pdo\Sqlite
        } else {
            $pdo->sqliteCreateFunction('FIELD', $impl, -1);
        }
    }
}
