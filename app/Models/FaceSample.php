<?php

declare(strict_types=1);

namespace App\Models;

use App\Observers\FaceIndexObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[ObservedBy([FaceIndexObserver::class])]
class FaceSample extends Model
{
    protected $fillable = ['student_id', 'image_path', 'embedding', 'dimension', 'model_version'];

    // 特徴量はJSONレスポンスに含めない
    protected $hidden = ['embedding'];

    protected function casts(): array
    {
        return ['embedding' => 'array'];
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}