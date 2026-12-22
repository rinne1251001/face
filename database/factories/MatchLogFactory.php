<?php

namespace Database\Factories;

use App\Models\MatchLog;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\Factory;

// 顔の照合ログ（照合するたびに1件。created_at だけ使う）
/** @extends Factory<MatchLog> */
class MatchLogFactory extends Factory
{
    protected $model = MatchLog::class;

    public function definition(): array
    {
        return [
            'student_id' => StudentFactory::new(),
            'second_student_id' => null, // 2番目に近かった生徒（そっくりの照合を作るときに、呼ぶ側で入れる）
            // 本人と一致したときの値（しきい値 0.75・差 0.05 より十分大きい）
            'similarity' => fake()->randomFloat(3, 0.78, 0.97),
            'margin' => fake()->randomFloat(3, 0.06, 0.35),
            'accepted' => true,
            'model_version' => config('face.model_version'),
            'teacher_id' => null, // 管理者の照合テストなら null
            // 1位と2位の組み合わせ（そっくり一覧の「何回目」・回数の絞り込みに使う。MatchLog::pairKeyOf()）
            //   モデルの保存（create()）なら MatchLog の saving で入るが、raw() の値を MatchLog::insert() でまとめて入れると
            //   saving が動かずに null のままになるので、ここでも入れる（TestAttendanceSeeder がまとめて入れている）
            //   上の student_id・second_student_id（呼ぶ側で渡した値を含む）が決まってから求める
            'pair_key' => fn (array $attributes): ?string => MatchLog::pairKeyOf(
                isset($attributes['student_id']) ? (int) $attributes['student_id'] : null,
                isset($attributes['second_student_id']) ? (int) $attributes['second_student_id'] : null,
            ),
        ];
    }

    // 一致しなかった照合（だれにも似ていない顔：1位の類似度がしきい値より低い。写りが悪い・登録されていない人など）
    //   margin は、小さいことも大きいこともある（類似度が低ければ、margin に関係なく認められない）
    public function rejected(): static
    {
        // fn () => [...] にすると、1件ごとに別の値になる（配列のままだと、count(10) の10件が全部同じ値になる）
        return $this->state(fn () => [
            'similarity' => fake()->randomFloat(3, 0.40, config('face.threshold') - 0.01),
            'margin' => fake()->randomFloat(3, 0.00, 0.30),
            'accepted' => false,
        ]);
    }

    // そっくりな生徒がいて、認められなかった照合（そっくり一覧に出る）
    //   1位の類似度はしきい値（0.75）以上だが、2位との差（margin）が規定値（0.05）より小さい
    //   2位の生徒は、呼ぶ側で second_student_id に入れる（例：->lookalike()->raw(['student_id' => 1, 'second_student_id' => 2])）
    public function lookalike(): static
    {
        return $this->state(fn () => [
            'similarity' => fake()->randomFloat(3, config('face.threshold'), 0.90),
            'margin' => fake()->randomFloat(3, 0.000, config('face.margin') - 0.001),
            'accepted' => false,
        ]);
    }

    // 照合した時刻
    public function at(CarbonInterface $time): static
    {
        return $this->state(['created_at' => $time->format('Y-m-d H:i:s')]);
    }
}
