<?php

namespace App\Services;

use App\Models\QuestionRecord;
use App\Models\Student;
use Illuminate\Support\Collection;

/**
 * 學生學習分析：知識卡進度與題目練習狀況（只用學生自己的作答資料）。
 *
 * 題目練習只算正式題：即學即測可重答，會讓答對率失真。
 */
class StudentLearningAnalyticsService
{
    public function __construct(
        private readonly StudentKnowledgeCardService $knowledgeCardService,
        private readonly StudentPracticeService $practiceService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function analytics(Student $student, int $courseId): array
    {
        $progress = $this->knowledgeCardService->progress($student, $courseId);
        $questions = collect($this->practiceService->list($student, $courseId)['questions']);

        $total = $progress['total'];
        $percent = $total > 0 ? round($progress['completed'] / $total * 100, 1) : 0.0;

        return [
            'progress_percent' => $percent,
            'activities' => [
                'knowledge_cards' => ['done' => $progress['completed'], 'total' => $progress['total']],
                'practice' => [
                    ...$this->practiceStats($questions),
                    'scopes' => collect([
                        StudentPracticeService::SCOPE_CARD,
                        StudentPracticeService::SCOPE_UNIT,
                        StudentPracticeService::SCOPE_CHAPTER,
                        StudentPracticeService::SCOPE_COURSE,
                    ])
                        ->map(fn (string $scope) => [
                            'scope' => $scope,
                            ...$this->practiceStats($questions->where('scope', $scope)),
                        ])
                        ->all(),
                ],
                'chapters' => collect($progress['chapters'])
                    ->map(fn (array $chapter) => [
                        'id' => $chapter['id'],
                        'name' => $chapter['name'],
                        'done' => $chapter['completed'],
                        'total' => $chapter['total'],
                    ])
                    ->all(),
            ],
        ];
    }

    /**
     * 答對率 = 答對 / 已批改，待批改的實作題不計。
     *
     * @param  Collection<int, array<string, mixed>>  $questions
     * @return array{total: int, answered: int, graded: int, correct: int, rate: float|null}
     */
    private function practiceStats(Collection $questions): array
    {
        $statuses = $questions
            ->pluck('practice')
            ->filter()
            ->pluck('status');

        $graded = $statuses->reject(fn (?string $status) => $status === null || $status === QuestionRecord::STATUS_PENDING);
        $correct = $graded->filter(fn (string $status) => $status === QuestionRecord::STATUS_CORRECT)->count();

        return [
            'total' => $questions->count(),
            'answered' => $statuses->count(),
            'graded' => $graded->count(),
            'correct' => $correct,
            'rate' => $graded->isEmpty() ? null : round($correct / $graded->count() * 100, 1),
        ];
    }
}
