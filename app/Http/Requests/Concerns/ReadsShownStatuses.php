<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Enums\AttendanceStatus;
use Illuminate\Validation\Validator;

/**
 * 出欠の表で、画面に出ていた（変更する前の）出欠（SubjectAttendanceRequest・ClassAttendanceRequest で共通）
 *   before … JSON の文字列。{ "セルのキー": "present" など }。表を出したときに、サーバーが全セルの分を入れておく（変えたセルだけではない）
 *     セルのキーは、statuses の添字を「-」でつないだもの（担当授業の表は「生徒ID-時限」、担任の表は「生徒ID-授業ID-時限」）
 *     セルごとの入力欄にすると、受講者の多い授業で PHP の max_input_vars（1000）を超えて、うしろのセルが黙って捨てられるので、1つにまとめる
 *   いまの記録がこれと違うセルは、画面を開いたあとで受付やほかの先生が変えたものなので、上書きしない（ApplyManualChanges）
 */
trait ReadsShownStatuses
{
    /** @var array<array-key, mixed>|null */
    private ?array $shown = null;

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            foreach ($this->cellKeys((array) $this->input('statuses', [])) as $key) {
                if (! in_array($this->shown()[$key] ?? null, AttendanceStatus::formValues(), true)) {
                    // 変更する前の出欠を送ってこない、古い画面
                    $validator->errors()->add('statuses', '画面が古いため、反映しませんでした。ページを再読み込みして、いまの記録を確かめてから、もう一度変更してください。');

                    return;
                }
            }
        }];
    }

    /**
     * そのセルに出ていた出欠（未記録なら null）。statuses にあるセルは after() で確かめてあるので、必ず入っている
     */
    public function shownStatus(int ...$cell): ?AttendanceStatus
    {
        $value = $this->shown()[implode('-', $cell)] ?? null;

        return AttendanceStatus::fromForm(is_string($value) ? $value : AttendanceStatus::UNRECORDED);
    }

    /** @return array<array-key, mixed> */
    private function shown(): array
    {
        if ($this->shown === null) {
            $before = $this->input('before');
            $decoded = is_string($before) ? json_decode($before, true) : null;
            $this->shown = is_array($decoded) ? $decoded : [];
        }

        return $this->shown;
    }

    /**
     * @param  array<array-key, mixed>  $statuses
     * @return list<string>
     */
    private function cellKeys(array $statuses, string $prefix = ''): array
    {
        $keys = [];
        foreach ($statuses as $index => $value) {
            $key = $prefix.$index;
            $keys = [...$keys, ...(is_array($value) ? $this->cellKeys($value, "{$key}-") : [$key])];
        }

        return $keys;
    }
}
