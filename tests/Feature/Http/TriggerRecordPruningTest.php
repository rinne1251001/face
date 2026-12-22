<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Http\Middleware\TriggerRecordPruning;
use Illuminate\Support\Facades\Route;
use ReflectionClassConstant;
use Tests\TestCase;

/**
 * 古い記録の削除を、受付の通信のついでに始めない（TriggerRecordPruning）
 *   だれでも送れる出席URLの通信も、受付なので、きっかけにしない
 */
class TriggerRecordPruningTest extends TestCase
{
    public function test_all_checkin_routes_are_skipped(): void
    {
        /** @var list<string> $skip */
        $skip = (new ReflectionClassConstant(TriggerRecordPruning::class, 'SKIP_ROUTES'))->getValue();

        foreach (['remote.show', 'remote.identify', 'remote.checkin', 'camera.lessons', 'camera.checkin.card', 'camera.checkin.store', 'camera.checkin.challenges',
            'teacher.checkin.card', 'teacher.checkin.store', 'teacher.checkin.challenges'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertTrue($route->named(...$skip), "{$name} は、きっかけにしない");
        }
        $this->assertFalse(Route::getRoutes()->getByName('admin.students.index')?->named(...$skip));
    }
}
