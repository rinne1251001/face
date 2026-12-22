<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Classroom;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// 教室の登録・編集（Admin\ClassroomController の store・update）。編集のときは、ルートの {room}
class ClassroomRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // 管理者かは、ルートの auth:admin で確かめ済み
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $room = $this->route('room');

        return [
            // 50文字まで（テーブルの列の長さ）。同じ名前の教室は作れない
            'name' => ['required', 'string', 'max:50', Rule::unique('classrooms')->ignore($room instanceof Classroom ? $room : null)],
            // 地下1階〜9階（地下はマイナス。0階はない）。画面の選択肢と同じ範囲
            'floor' => ['required', 'integer', 'between:-1,9', 'not_in:0'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'name' => '教室名',
            'floor' => '階',
        ];
    }

    /** @return array<string, mixed> 保存する値（classrooms の列） */
    public function toAttributes(): array
    {
        return $this->safe(['name', 'floor']);
    }
}
