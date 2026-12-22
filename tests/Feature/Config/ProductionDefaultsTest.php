<?php

declare(strict_types=1);

namespace Tests\Feature\Config;

use PDO;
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
        'RATE_LIMIT_LOGIN_IP', 'RATE_LIMIT_REMOTE_IDENTIFY', 'RATE_LIMIT_REMOTE_IDENTIFY_SESSION', 'RATE_LIMIT_REMOTE_IDENTIFY_LINK',
        'RATE_LIMIT_REMOTE_CHECKIN_SESSION', 'RATE_LIMIT_REMOTE_CHECKIN_LINK',
    ];

    public function test_rate_limits_default_to_production_values(): void
    {
        $set = array_values(array_filter(self::RATE_LIMIT_ENV, static fn (string $name): bool => env($name) !== null));
        if ($set !== []) {
            $this->markTestSkipped('.env で回数制限を変えているので、既定の値は確かめない（'.implode(', ', $set).'）');
        }

        $this->assertSame([
            'login' => 5,
            'login_ip' => 60,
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
            'remote_identify_session' => 20,
            'remote_identify_link' => 200,
            'remote_checkin_session' => 20,
            'remote_checkin_link' => 200,
        ], config('school.rate_limits'));
    }

    // データベースにつなぐときの待ち時間は、受付の端末が待つ時間（8秒）より短い（PHP の既定は 30 秒）
    public function test_database_connect_timeout_is_short(): void
    {
        foreach (['mysql', 'mariadb'] as $connection) {
            $timeout = config("database.connections.{$connection}.options")[PDO::ATTR_TIMEOUT] ?? null;
            $this->assertIsInt($timeout);
            $this->assertGreaterThan(0, $timeout);
            $this->assertLessThan(8, $timeout);
        }
    }

    // 例外のメッセージに SQL の値（氏名・IDm など）を入れない（ログに個人情報を残さない）
    public function test_query_errors_do_not_include_bindings(): void
    {
        foreach (['sqlite', 'mysql', 'mariadb'] as $connection) {
            $this->assertTrue(config("database.connections.{$connection}.mask_bindings_in_exception_messages"), $connection);
        }
    }

    // セッション（検索した氏名・IDm などが入る）は、暗号化して置く
    public function test_sessions_are_encrypted_by_default(): void
    {
        $example = (string) file_get_contents(base_path('.env.example'));

        $this->assertStringContainsString("env('SESSION_ENCRYPT', true)", (string) file_get_contents(config_path('session.php')));
        $this->assertMatchesRegularExpression('/^SESSION_ENCRYPT=true$/m', $example);
        $this->assertMatchesRegularExpression('/^ADMIN_ALLOWED_IPS=$/m', $example); // 書き忘れたまま、どこからでも開けるようにしない
    }
}
