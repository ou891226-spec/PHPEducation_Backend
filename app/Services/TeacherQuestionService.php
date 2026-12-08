<?php

namespace App\Services;

use App\Models\Bloom;
use App\Support\AnswerText;
use App\Models\Course;
use App\Models\KnowledgeCard;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\QuestionRecord;
use App\Models\QuestionSubAnswer;
use App\Models\Teacher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TeacherQuestionService
{
    /**
     * @return list<array<string, mixed>>
     */
    public function listForCourse(Teacher $teacher, int $courseId): array
    {
        $course = $this->ownedCourse($teacher, $courseId);

        return $course->questions()
            ->with(['options', 'subAnswers', 'knowledgeCards:id,title,example'])
            ->orderBy('id')
            ->get()
            ->map(fn (Question $question) => $this->formatQuestion($question))
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function create(Teacher $teacher, int $courseId, array $data): array
    {
        $course = $this->ownedCourse($teacher, $courseId);
        $cardIds = $this->ownedCardIds($course, $data['knowledge_card_ids']);

        $question = DB::transaction(function () use ($teacher, $course, $data, $cardIds): Question {
            $question = Question::query()->create([
                'course_id' => $course->id,
                'teacher_id' => $teacher->id,
                'title' => $data['title'],
                'type' => $data['type'],
                'question_content' => $data['question_content'],
                'bloom_id' => $data['bloom_id'],
                'description' => $data['description'] ?? null,
                'show_example' => (bool) ($data['show_example'] ?? true),
                'starter_code' => $this->codingField($data, 'starter_code'),
                'expected_output' => $this->codingField($data, 'expected_output'),
                'reference_answer' => $this->codingField($data, 'reference_answer'),
                'solo' => $this->codingSolo($data),
            ]);

            $this->syncChildren($question, $data);
            $question->knowledgeCards()->sync($cardIds);

            return $question;
        });

        return $this->formatQuestion($this->loadQuestion($question->id));
    }

    /**
     * @return array<string, mixed>
     */
    public function findForTeacher(Teacher $teacher, int $questionId): array
    {
        return $this->formatQuestion($this->ownedQuestion($teacher, $questionId));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function update(Teacher $teacher, int $questionId, array $data): array
    {
        $question = $this->ownedQuestion($teacher, $questionId);
        $cardIds = $this->ownedCardIds($question->course, $data['knowledge_card_ids']);

        DB::transaction(function () use ($question, $data, $cardIds): void {
            $question->update([
                'title' => $data['title'],
                'type' => $data['type'],
                'question_content' => $data['question_content'],
                'bloom_id' => $data['bloom_id'],
                'description' => $data['description'] ?? null,
                'show_example' => (bool) ($data['show_example'] ?? $question->show_example),
                'starter_code' => $this->codingField($data, 'starter_code'),
                'expected_output' => $this->codingField($data, 'expected_output'),
                'reference_answer' => $this->codingField($data, 'reference_answer'),
                'solo' => $this->codingSolo($data),
            ]);

            $this->syncChildren($question->fresh(), $data);
            $question->knowledgeCards()->sync($cardIds);
        });

        return $this->formatQuestion($this->loadQuestion($question->id));
    }

    public function delete(Teacher $teacher, int $questionId): void
    {
        $question = $this->ownedQuestion($teacher, $questionId);

        DB::transaction(function () use ($question): void {
            // 有作答也直接刪：先清作答（subs／ai_feedback 靠 FK cascade）
            $question->records()->delete();
            $question->delete();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function syncChildren(Question $question, array $data): void
    {
        $question->options()->delete();
        $question->subAnswers()->delete();

        if (in_array($question->type, Question::OPTION_TYPES, true)) {
            foreach ($data['options'] as $option) {
                $isAnswer = (bool) $option['is_answer'];
                // 正解沿用 Bloom 預設、其他選項預設 S1；收到 solo 時每個選項都可自行覆寫。
                $defaultSolo = $isAnswer
                    ? Bloom::defaultCorrectSolo($question->bloom_id)
                    : QuestionOption::SOLO_DEFAULT;
                $question->options()->create([
                    'title' => $option['title'],
                    'description' => $option['description'] ?? null,
                    'is_answer' => $isAnswer,
                    'solo' => isset($option['solo']) ? (int) $option['solo'] : $defaultSolo,
                ]);
            }

            return;
        }

        if (in_array($question->type, Question::SUB_ANSWER_TYPES, true)) {
            $defaultSolo = match ($question->type) {
                Question::TYPE_FILL => Bloom::defaultCorrectSolo($question->bloom_id),
                default => QuestionRecord::SOLO_RELATIONAL,
            };
            foreach ($data['sub_answers'] as $sub) {
                $question->subAnswers()->create([
                    'sub_id' => (int) $sub['sub_id'],
                    'answer' => $sub['answer'],
                    'accepted_answers' => $this->acceptedAnswerStrings($sub),
                    'description' => $sub['description'] ?? null,
                    'solo' => isset($sub['solo']) ? (int) $sub['solo'] : $defaultSolo,
                ]);
            }
        }
    }

    /**
     * @param  list<int>  $cardIds
     * @return list<int>
     */
    private function ownedCardIds(Course $course, array $cardIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $cardIds)));

        $owned = KnowledgeCard::query()
            ->whereIn('id', $ids)
            ->where(function (Builder $query) use ($course): void {
                $query->where('course_id', $course->id)
                    ->orWhereHas(
                        'unit.chapter',
                        fn (Builder $chapter) => $chapter->where('course_id', $course->id)
                    )->orWhereHas(
                        'units.chapter',
                        fn (Builder $chapter) => $chapter->where('course_id', $course->id)
                    )->orWhere(function (Builder $orphaned) use ($course): void {
                    $orphaned->whereNull('unit_id')
                        ->whereHas(
                            'questions',
                            fn (Builder $questions) => $questions->where('course_id', $course->id)
                        );
                });
            })
            ->pluck('id')
            ->all();

        if (count($owned) !== count($ids)) {
            throw ValidationException::withMessages([
                'knowledge_card_ids' => ['知識卡必須屬於此課程。'],
            ]);
        }

        return $ids;
    }

    /**
     * 去掉空白、與標準答案重複、以及彼此重複的其他答案。
     *
     * @param  array<string, mixed>  $sub
     * @return list<string>|null
     */
    private function acceptedAnswerStrings(array $sub): ?array
    {
        $raw = $sub['accepted_answers'] ?? null;
        if (! is_array($raw)) {
            return null;
        }

        $primary = AnswerText::normalize((string) ($sub['answer'] ?? ''));
        $kept = [];
        $seen = [];

        foreach ($raw as $item) {
            if (! is_string($item)) {
                continue;
            }

            $trimmed = trim($item);
            $normalized = AnswerText::normalize($trimmed);
            if ($normalized === '' || $normalized === $primary || isset($seen[$normalized])) {
                continue;
            }

            $seen[$normalized] = true;
            $kept[] = $trimmed;
        }

        return $kept === [] ? null : $kept;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function codingField(array $data, string $key): ?string
    {
        if (($data['type'] ?? null) !== Question::TYPE_CODING) {
            return null;
        }

        $value = $data[$key] ?? null;
        if (! is_string($value) || $value === '') {
            return null;
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function codingSolo(array $data): ?int
    {
        if (($data['type'] ?? null) !== Question::TYPE_CODING) {
            return null;
        }

        if (! isset($data['solo']) || $data['solo'] === null || $data['solo'] === '') {
            return QuestionRecord::SOLO_RELATIONAL;
        }

        return (int) $data['solo'];
    }

    private function ownedCourse(Teacher $teacher, int $courseId): Course
    {
        $course = Course::query()
            ->where('teacher_id', $teacher->id)
            ->whereKey($courseId)
            ->first();

        if ($course === null) {
            throw new ModelNotFoundException();
        }

        return $course;
    }

    private function ownedQuestion(Teacher $teacher, int $questionId): Question
    {
        $question = Question::query()
            ->with(['options', 'subAnswers', 'knowledgeCards:id,title,example', 'course'])
            ->whereKey($questionId)
            ->whereHas('course', fn (Builder $course) => $course->where('teacher_id', $teacher->id))
            ->first();

        if ($question === null) {
            throw new ModelNotFoundException();
        }

        return $question;
    }

    private function loadQuestion(int $questionId): Question
    {
        return Question::query()
            ->with(['options', 'subAnswers', 'knowledgeCards:id,title,example'])
            ->findOrFail($questionId);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatQuestion(Question $question): array
    {
        return [
            'id' => $question->id,
            'course_id' => $question->course_id,
            'teacher_id' => $question->teacher_id,
            'title' => $question->title,
            'type' => $question->type,
            'question_content' => $question->question_content,
            'bloom_id' => $question->bloom_id,
            'description' => $question->description,
            'show_example' => (bool) $question->show_example,
            'starter_code' => $question->starter_code,
            'expected_output' => $question->expected_output,
            'reference_answer' => $question->reference_answer,
            'solo' => $question->solo !== null ? (int) $question->solo : null,
            'knowledge_card_ids' => $question->knowledgeCards->pluck('id')->values()->all(),
            'knowledge_cards' => $question->knowledgeCards
                ->map(fn (KnowledgeCard $card) => [
                    'id' => $card->id,
                    'title' => $card->title,
                    'example' => $card->example,
                ])
                ->values()
                ->all(),
            'options' => $question->options
                ->map(fn (QuestionOption $option) => [
                    'id' => $option->id,
                    'title' => $option->title,
                    'description' => $option->description,
                    'is_answer' => (bool) $option->is_answer,
                    'solo' => (int) $option->solo,
                ])
                ->values()
                ->all(),
            'sub_answers' => $question->subAnswers
                ->map(fn (QuestionSubAnswer $sub) => [
                    'id' => $sub->id,
                    'sub_id' => $sub->sub_id,
                    'answer' => $sub->answer,
                    'accepted_answers' => array_values($sub->accepted_answers ?? []),
                    'description' => $sub->description,
                    'solo' => (int) $sub->solo,
                ])
                ->values()
                ->all(),
            'created_at' => $question->created_at,
            'updated_at' => $question->updated_at,
        ];
    }
}
