<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\Student;
use App\Services\Face\FaceIndexVersion;
use Illuminate\Database\Eloquent\Model;

/** FaceSample と Student に #[ObservedBy([FaceIndexObserver::class])] で付ける */
final readonly class FaceIndexObserver
{
    public function __construct(private FaceIndexVersion $version) {}

    public function created(Model $model): void
    {
        $this->version->bump();
    }

    public function updated(Model $model): void
    {
        if ($model instanceof Student && $model->wasChanged('is_active')) {
            $this->version->bump();
        }
    }

    public function deleted(Model $model): void
    {
        $this->version->bump();
    }
}
