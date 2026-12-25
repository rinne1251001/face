<?php

declare(strict_types=1);

namespace App\Models;

use App\Observers\TimetableObserver;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

// 教室（例：301教室・3階）
#[ObservedBy([TimetableObserver::class])]
class Classroom extends Model
{
    protected $fillable = ['name', 'floor'];

    protected function casts(): array
    {
        return ['floor' => 'integer'];
    }

    // この教室に置いてあるカメラ（パソコン）。まだ登録していなければ null
    /** @return HasOne<Camera, $this> */
    public function camera(): HasOne
    {
        return $this->hasOne(Camera::class);
    }

    // この教室をホームルームにしているクラス
    /** @return HasMany<SchoolClass, $this> */
    public function schoolClasses(): HasMany
    {
        return $this->hasMany(SchoolClass::class);
    }

    // この教室を選んである、時間割の「教室と担当教師」の行（前の時間割の行も）
    /** @return HasMany<SubjectScheduleRoom, $this> */
    public function scheduleRooms(): HasMany
    {
        return $this->hasMany(SubjectScheduleRoom::class);
    }

    /**
     * この教室を使っているところ（使っていれば削除しない。削除すると、その授業の受付が、別の教室に切り替わってしまうため）
     *   今年度とこれからの年度だけを数える。終わった年度の時間割で使っていた教室は、削除できる
     *     （受付には関係ない。過去のカレンダーに教室名が出なくなるだけで、出欠の記録と出席率は変わらない）
     *
     * @param  CarbonInterface  $today  この日に終わっていない年度を数える
     * @return array{schedules: int, homerooms: int, students: int} 時間割で使う授業の数・ホームルームにしているクラスの数・この教室を選んである生徒の数
     */
    public function usage(CarbonInterface $today): array
    {
        $years = AcademicYear::query()->whereDate('end_date', '>=', $today)->select('id');
        $subjects = Subject::query()->whereIn('academic_year_id', $years)->select('id');

        return [
            'schedules' => Subject::query()
                ->whereIn('academic_year_id', $years)
                ->whereHas('schedules.rooms', fn (Builder $room): Builder => $room->where('classroom_id', $this->id)) // いまの時間割
                ->count(),
            'homerooms' => $this->schoolClasses()->whereIn('academic_year_id', $years)->count(),
            'students' => DB::table('subject_student_rooms')
                ->where('classroom_id', $this->id)
                ->whereIn('subject_id', $subjects)
                ->distinct()
                ->count('student_id'),
        ];
    }

    // 画面表示用：「3階」「地下1階」（$classroom->floor_label で使える）
    /** @return Attribute<string, never> */
    protected function floorLabel(): Attribute
    {
        return Attribute::make(get: fn () => $this->floor < 0
            ? '地下'.abs($this->floor).'階'
            : "{$this->floor}階");
    }
}
