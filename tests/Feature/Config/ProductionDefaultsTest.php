<?php

declare(strict_types=1);

namespace Tests\Feature\Config;

use Tests\TestCase;

/**
 * .env に書かないときの値が、本番の値になっているか（大人数で試すときの値を、既定にしたままにしない）
 */
class ProductionDefaultsTest extends TestCase
{
    private const RATE_LIMIT_ENV = [
        'RATE_LIMIT_LOGIN', 'RATE_LIMIT_PASSWORD', 'RATE_LIMIT_CHECKIN', 'RATE_LIMIT_CHECKIN_QUEUED', 'RATE_LIMIT_CHECKIN_TOTAL',
        'RATE_LIMIT_CAMERA_CHECKIN', 'RATE_LIMIT_CAMERA_CHECKIN_QUEUED', 'RATE_LIMIT_CAMERA_CHECKIN_TOTAL',
        'RATE_LIMIT_CAMERA_LESSONS', 'RATE_LIMIT_FACE_MATCH', 'RATE_LIMIT_CARD_MATCH', 'RATE_LIMIT_CSP_REPORT',
        'RATE_LIMIT_REMOTE_IDENTIFY', 'RATE_LIMIT_REMOTE_IDENTIFY_IP', 'RATE_LIMIT_REMOTE_CHECKIN',
    ];

    public function test_rate_limits_default_to_production_values(): void
    {
        $set = array_values(array_filter(self::RATE_LIMIT_ENV, static fn (string $name): bool => env($name) !== null));
        if ($set !== []) {
            $this->markTestSkipped('.env で回数制限を変えているので、既定の値は確かめない（'.implode(', ', $set).'）');
        }

        $this->assertSame([
            'login' => 5,
            'password' => 5,
            'checkin' => 120,
            'checkin_queued' => 120,
            'checkin_total' => 180,
            'camera_checkin' => 120,
            'camera_checkin_queued' => 120,
            'camera_checkin_total' => 180,
            'camera_lessons' => 60,
            'face_match' => 60,
            'card_match' => 120,
            'csp_report' => 30,
            'remote_identify' => 10,
            'remote_identify_ip' => 200,
            'remote_checkin' => 200,
        ], config('school.rate_limits'));
    }

    // 例外のメッセージに SQL の値（氏名・IDm など）を入れない（ログに個人情報を残さない）
    public function test_query_errors_do_not_include_bindings(): void
    {
        foreach (['sqlite', 'mysql', 'mariadb'] as $connection) {
            $this->assertTrue(config("database.connections.{$connection}.mask_bindings_in_exception_messages"), $connection);
        }
    }
}
