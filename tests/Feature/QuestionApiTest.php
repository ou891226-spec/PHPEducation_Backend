<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\KnowledgeCard;
use App\Models\KnowledgeCardCompletion;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\QuestionRecord;
use App\Models\QuestionSubAnswer;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\Unit;
use Database\Seeders\DatabaseSeeder;
use Tests\TestCase;

class QuestionApiTest extends TestCase
{
    private const PASSWORD = DatabaseSeeder::TEST_PASSWORD;

    public function test_student_can_get_course_questions_without_answers(): void
    {
        $course = $this->yingCourse();
        $choice = $this->makeChoiceQuestion($course);
        $this->makeDebugQuestion($course);
        $this->makeCodingQuestion($course);

        $response = $this->withToken($this->studentToken())
            ->getJson("/api/v1/student/courses/{$course->id}/questions");

        $response->assertOk()
            ->assertJsonCount(3, 'questions')
            ->assertJsonMissingPath('questions.0.bloom_id')
            ->assertJsonMissingPath('questions.0.options.0.is_answer')
            ->assertJsonMissing(['answer', 'solo']);

        $show = $this->withToken($this->studentToken())
            ->getJson("/api/v1/student/questions/{$choice->id}");

        $show->assertOk()
            ->assertJsonPath('question.type', Question::TYPE_CHOICE)
            ->assertJsonMissingPath('question.bloom_id')
            ->assertJsonMissingPath('question.options.0.is_answer')
            ->assertJsonMissingPath('question.options.0.description')
            ->assertJsonPath('question.examples', [])
            ->assertJsonPath('question.description', '能否辨識 PHP 變數');

        $coding = Question::query()->where('course_id', $course->id)->where('type', Question::TYPE_CODING)->firstOrFail();
        $this->withToken($this->studentToken())
            ->getJson("/api/v1/student/questions/{$coding->id}")
            ->assertOk()
            ->assertJsonPath('question.examples', [])
            ->assertJsonPath('question.starter_code', '$a = 10;')
            ->assertJsonMissingPath('question.expected_output')
            ->assertJsonMissingPath('question.reference_answer');

        $shown = $this->makeCodingQuestion($course, true);
        $this->withToken($this->studentToken())
            ->getJson("/api/v1/student/questions/{$shown->id}")
            ->assertOk()
            ->assertJsonPath('question.examples.0', '$name = "PHP";');

        $debug = Question::query()->where('course_id', $course->id)->where('type', Question::TYPE_DEBUG)->firstOrFail();
        $this->withToken($this->studentToken())
            ->getJson("/api/v1/student/questions/{$debug->id}")
            ->assertOk()
            ->assertJsonPath('question.debug_error_count', 1)
            ->assertJsonMissingPath('question.sub_ids')
            ->assertJsonMissing(['answer']);
    }

    public function test_unenrolled_student_cannot_get_questions(): void
    {
        $course = Course::query()->where('name', '網際系統設計')->where('class_name', '資管')->firstOrFail();
        $this->makeChoiceQuestion($course);

        $this->withToken($this->studentToken())
            ->getJson("/api/v1/student/courses/{$course->id}/questions")
            ->assertNotFound();
    }

    public function test_student_can_submit_choice_question(): void
    {
        $course = $this->yingCourse();
        $question = $this->makeChoiceQuestion($course);
        $correct = $question->options()->where('is_answer', true)->firstOrFail();

        $this->withToken($this->studentToken())
            ->getJson("/api/v1/student/questions/{$question->id}")
            ->assertOk()
            ->assertJsonPath('question.practice', null);

        $this->withToken($this->studentToken())
            ->postJson("/api/v1/student/questions/{$question->id}/submit", [
                'option_id' => $correct->id,
            ])
            ->assertOk()
            ->assertJsonPath('system_status', QuestionRecord::STATUS_CORRECT)
            ->assertJsonPath('record.teacher_status', QuestionRecord::STATUS_CORRECT)
            ->assertJsonPath('record.solo', $correct->solo)
            ->assertJsonPath('explanation', '變數用來存放資料');

        $this->withToken($this->studentToken())
            ->getJson("/api/v1/student/courses/{$course->id}/questions")
            ->assertOk()
            ->assertJsonPath('questions.0.practice.status', QuestionRecord::STATUS_CORRECT);
    }

    public function test_practice_question_can_only_be_answered_once(): void
    {
        $question = $this->makeChoiceQuestion($this->yingCourse());
        $correct = $question->options()->where('is_answer', true)->firstOrFail();
        $wrong = $question->options()->where('is_answer', false)->firstOrFail();

        $this->withToken($this->studentToken())
            ->postJson("/api/v1/student/questions/{$question->id}/submit", [
                'option_id' => $wrong->id,
            ])
            ->assertOk()
            ->assertJsonPath('system_status', QuestionRecord::STATUS_WRONG)
            ->assertJsonPath('review.my_answer', 'B')
            ->assertJsonPath('review.correct_answer', 'A')
            ->assertJsonPath('review.explanation', '變數用來存放資料')
            ->assertJsonPath('review.options.0.title', 'A')
            ->assertJsonPath('review.options.0.description', '變數用來存放資料')
            ->assertJsonPath('review.options.0.is_answer', true);

        $this->withToken($this->studentToken())
            ->postJson("/api/v1/student/questions/{$question->id}/submit", [
                'option_id' => $correct->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('question');

        $this->assertSame(1, QuestionRecord::query()->where('question_id', $question->id)->count());

        $this->withToken($this->studentToken())
            ->getJson("/api/v1/student/questions/{$question->id}")
            ->assertOk()
            ->assertJsonPath('question.practice.status', QuestionRecord::STATUS_WRONG)
            ->assertJsonPath('question.practice.review.my_answer', 'B')
            ->assertJsonPath('question.practice.review.correct_answer', 'A');

        $wrongIds = collect($this->withToken($this->studentToken())
            ->getJson("/api/v1/student/courses/{$question->course_id}/questions?status=wrong")
            ->assertOk()
            ->json('questions'))->pluck('id');
        $this->assertTrue($wrongIds->contains($question->id));

        $correctIds = collect($this->withToken($this->studentToken())
            ->getJson("/api/v1/student/courses/{$question->course_id}/questions?status=correct")
            ->assertOk()
            ->json('questions'))->pluck('id');
        $this->assertFalse($correctIds->contains($question->id));

        $unansweredIds = collect($this->withToken($this->studentToken())
            ->getJson("/api/v1/student/courses/{$question->course_id}/questions?status=unanswered")
            ->assertOk()
            ->json('questions'))->pluck('id');
        $this->assertFalse($unansweredIds->contains($question->id));
    }

    public function test_continue_points_to_the_next_unanswered_practice_question(): void
    {
        $course = $this->yingCourse();
        $first = $this->makeChoiceQuestion($course);
        $second = $this->makeChoiceQuestion($course);
        $wrong = $first->options()->where('is_answer', false)->firstOrFail();

        $this->withToken($this->studentToken())
            ->postJson("/api/v1/student/questions/{$first->id}/submit", [
                'option_id' => $wrong->id,
            ])
            ->assertOk();

        $this->withToken($this->studentToken())
            ->getJson("/api/v1/student/courses/{$course->id}/questions?status=wrong")
            ->assertOk()
            ->assertJsonPath('continue.question_id', $second->id)
            ->assertJsonPath('continue.title', $second->title)
            ->assertJsonPath('questions.0.id', $first->id);
    }

    public function test_fill_accepts_fullwidth_punctuation_as_halfwidth(): void
    {
        $question = $this->makeQuestion($this->yingCourse(), Question::TYPE_FILL, 'PHP結束');
        QuestionSubAnswer::query()->create([
            'question_id' => $question->id,
            'sub_id' => 1,
            'answer' => ';',
            'solo' => QuestionSubAnswer::SOLO_CORRECT,
        ]);

        $this->withToken($this->studentToken())
            ->postJson("/api/v1/student/questions/{$question->id}/submit", [
                'answers' => ['1' => '；'],
            ])
            ->assertOk()
            ->assertJsonPath('system_status', QuestionRecord::STATUS_CORRECT)
            ->assertJsonPath('record.subs.0.is_right', true);

        $this->assertDatabaseHas('question_record_subs', [
            'sub_id' => 1,
            'answer' => '；',
            'is_right' => 1,
        ]);
    }

    public function test_fill_accepts_any_registered_answer_string(): void
    {
        $question = $this->makeQuestion($this->yingCourse(), Question::TYPE_FILL, '印出變數');
        QuestionSubAnswer::query()->create([
            'question_id' => $question->id,
            'sub_id' => 1,
            'answer' => 'print(name)',
            'accepted_answers' => ['print (name)'],
            'solo' => QuestionSubAnswer::SOLO_CORRECT,
        ]);

        $this->withToken($this->studentToken())
            ->postJson("/api/v1/student/questions/{$question->id}/submit", [
                'answers' => ['1' => 'print (name)'],
            ])
            ->assertOk()
            ->assertJsonPath('system_status', QuestionRecord::STATUS_CORRECT)
            ->assertJsonPath('record.subs.0.is_right', true)
            ->assertJsonPath('review.subs.0.correct_answer', 'print(name) 或 print (name)');
    }

    public function test_student_can_submit_debug_question(): void
    {
        $question = $this->makeDebugQuestion($this->yingCourse());

        $this->withToken($this->studentToken())
            ->postJson("/api/v1/student/questions/{$question->id}/submit", [
                'code_line' => 3,
                'answer' => '$name = "Ada";',
            ])
            ->assertOk()
            ->assertJsonPath('system_status', QuestionRecord::STATUS_CORRECT)
            ->assertJsonPath('description', '漏了錢字號')
            ->assertJsonPath('record.subs.0.sub_id', 3)
            ->assertJsonPath('record.subs.0.is_right', true)
            ->assertJsonMissingPath('record.solo')
            ->assertJsonMissingPath('record.subs.0.solo');

        $this->assertDatabaseHas('question_record_subs', [
            'sub_id' => 3,
            'answer' => '$name = "Ada";',
            'is_right' => 1,
        ]);
    }

    public function test_fill_records_configured_solo_for_each_cell_and_parent(): void
    {
        $cases = [
            [['1' => 'x', '2' => 'y'], 1, 0, 'B12', [1, 1]],
            [['1' => 'define', '2' => 'y'], 1, 1, 'B12', [3, 1]],
            [['1' => 'define', '2' => 'PI'], 3, 2, 'B12', [3, 4]],
            [['1' => 'define', '2' => 'PI'], 3, 2, 'B11', [3, 4]],
        ];

        foreach ($cases as $index => [$answers, $solo, $correctCount, $bloomId, $subSolos]) {
            $question = $this->makeQuestion($this->yingCourse(), Question::TYPE_FILL, "PI常數{$index}");
            $question->update(['bloom_id' => $bloomId]);
            QuestionSubAnswer::query()->create([
                'question_id' => $question->id,
                'sub_id' => 1,
                'answer' => 'define',
                'solo' => 3,
            ]);
            QuestionSubAnswer::query()->create([
                'question_id' => $question->id,
                'sub_id' => 2,
                'answer' => 'PI',
                'solo' => 4,
            ]);

            $this->withToken($this->studentToken())
                ->postJson("/api/v1/student/questions/{$question->id}/submit", [
                    'answers' => $answers,
                ])
                ->assertOk()
                ->assertJsonPath('record.solo', $solo)
                ->assertJsonPath('record.result.correct', $correctCount)
                ->assertJsonPath('record.result.total', 2)
                ->assertJsonPath('record.subs.0.solo', $subSolos[0])
                ->assertJsonPath('record.subs.1.solo', $subSolos[1])
                ->assertJsonPath('review.subs.1.my_answer', $answers['2'])
                ->assertJsonPath('review.subs.1.correct_answer', 'PI');

            $this->assertDatabaseHas('question_records', [
                'question_id' => $question->id,
                'solo' => $solo,
            ]);
        }
    }

    public function test_interpret_parent_solo_is_four_when_all_correct(): void
    {
        $cases = [
            [['1' => 'x', '2' => 'y'], 1],
            [['1' => 'A', '2' => 'y'], 2],
            [['1' => 'A', '2' => 'B'], 4],
        ];

        foreach ($cases as $index => [$answers, $solo]) {
            $question = $this->makeQuestion($this->yingCourse(), Question::TYPE_INTERPRET, "解讀{$index}");
            QuestionSubAnswer::query()->create(['question_id' => $question->id, 'sub_id' => 1, 'answer' => 'A', 'solo' => 4]);
            QuestionSubAnswer::query()->create(['question_id' => $question->id, 'sub_id' => 2, 'answer' => 'B', 'solo' => 4]);

            $this->withToken($this->studentToken())
                ->postJson("/api/v1/student/questions/{$question->id}/submit", ['answers' => $answers])
                ->assertOk();

            $this->assertDatabaseHas('question_records', ['question_id' => $question->id, 'solo' => $solo]);
        }
    }

    public function test_teacher_can_review_with_solo_levels(): void
    {
        $question = $this->makeQuestion($this->yingCourse(), Question::TYPE_INTERPRET, '解讀覆核');
        QuestionSubAnswer::query()->create(['question_id' => $question->id, 'sub_id' => 1, 'answer' => 'A', 'solo' => 4]);
        QuestionSubAnswer::query()->create(['question_id' => $question->id, 'sub_id' => 2, 'answer' => 'B', 'solo' => 4]);

        $recordId = $this->withToken($this->studentToken())
            ->postJson("/api/v1/student/questions/{$question->id}/submit", ['answers' => ['1' => 'A', '2' => 'y']])
            ->assertOk()
            ->json('record.id');

        $teacherToken = $this->loginToken('teacher2@school.edu.tw');

        $this->withToken($teacherToken)
            ->putJson("/api/v1/teacher/question-records/{$recordId}", ['solo' => 3])
            ->assertOk()
            ->assertJsonPath('record.solo', 3)
            ->assertJsonPath('record.teacher_status', QuestionRecord::STATUS_WRONG);

        $this->withToken($teacherToken)
            ->putJson("/api/v1/teacher/question-records/{$recordId}", ['solo' => 4])
            ->assertOk()
            ->assertJsonPath('record.solo', 4)
            ->assertJsonPath('record.teacher_status', QuestionRecord::STATUS_CORRECT);

        $this->withToken($teacherToken)
            ->putJson("/api/v1/teacher/question-records/{$recordId}", ['solo' => 5])
            ->assertOk()
            ->assertJsonPath('record.solo', 5)
            ->assertJsonPath('record.teacher_status', QuestionRecord::STATUS_CORRECT);

        $this->withToken($teacherToken)
            ->putJson("/api/v1/teacher/question-records/{$recordId}", ['solo' => 6])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('solo');
    }

    public function test_debug_parent_solo_counts_lines_and_answers_separately(): void
    {
        $cases = [
            [['4' => 'echo $a;', '9' => 'return $b;'], 4, QuestionRecord::STATUS_CORRECT],
            [['4' => 'return $b;', '9' => 'echo $a;'], 3, QuestionRecord::STATUS_WRONG],
            [['4' => 'echo $a;', '9' => 'x'], 2, QuestionRecord::STATUS_WRONG],
            [['5' => 'echo $a;', '9' => 'return $b;'], 1, QuestionRecord::STATUS_WRONG],
        ];

        foreach ($cases as $index => [$answers, $solo, $status]) {
            $question = $this->makeQuestion($this->yingCourse(), Question::TYPE_DEBUG, "除錯{$index}");
            QuestionSubAnswer::query()->create(['question_id' => $question->id, 'sub_id' => 4, 'answer' => 'echo $a;', 'solo' => 4]);
            QuestionSubAnswer::query()->create(['question_id' => $question->id, 'sub_id' => 9, 'answer' => 'return $b;', 'solo' => 4]);

            $this->withToken($this->studentToken())
                ->postJson("/api/v1/student/questions/{$question->id}/submit", ['answers' => $answers])
                ->assertOk()
                ->assertJsonPath('system_status', $status);

            $this->assertDatabaseHas('question_records', ['question_id' => $question->id, 'solo' => $solo]);
        }
    }

    public function test_choice_record_solo_follows_the_option(): void
    {
        $question = $this->makeChoiceQuestion($this->yingCourse());
        $question->update(['bloom_id' => 'B22']);
        $correct = $question->options()->where('is_answer', true)->firstOrFail();
        $correct->update(['solo' => 3]);

        $this->withToken($this->studentToken())
            ->postJson("/api/v1/student/questions/{$question->id}/submit", ['option_id' => $correct->id])
            ->assertOk();

        $this->assertDatabaseHas('question_records', ['question_id' => $question->id, 'solo' => 3]);
    }

    public function test_student_can_submit_coding_question_as_pending(): void
    {
        $question = $this->makeCodingQuestion($this->yingCourse());

        $this->withToken($this->studentToken())
            ->postJson("/api/v1/student/questions/{$question->id}/submit", [
                'code' => '<?php echo "hi";',
            ])
            ->assertOk()
            ->assertJsonPath('message', '已提交')
            ->assertJsonPath('system_status', QuestionRecord::STATUS_PENDING)
            ->assertJsonPath('record.teacher_status', QuestionRecord::STATUS_PENDING)
            ->assertJsonPath('record.result', '<?php echo "hi";');
    }

    public function test_teacher_can_list_and_review_records(): void
    {
        $course = $this->yingCourse();
        $question = $this->makeChoiceQuestion($course);
        $correct = $question->options()->where('is_answer', true)->firstOrFail();

        $submit = $this->withToken($this->studentToken())
            ->postJson("/api/v1/student/questions/{$question->id}/submit", [
                'option_id' => $correct->id,
            ]);
        $recordId = $submit->json('record.id');

        $teacherToken = $this->loginToken('teacher2@school.edu.tw');

        $this->withToken($teacherToken)
            ->getJson("/api/v1/teacher/courses/{$course->id}/question-records")
            ->assertOk()
            ->assertJsonPath('records.0.result', (string) $correct->id)
            ->assertJsonPath('records.0.system_status', QuestionRecord::STATUS_CORRECT);

        $this->withToken($teacherToken)
            ->putJson("/api/v1/teacher/question-records/{$recordId}", [
                'solo' => QuestionRecord::SOLO_WRONG,
            ])
            ->assertOk()
            ->assertJsonPath('record.solo', QuestionRecord::SOLO_WRONG);

        $this->withToken($this->loginToken('teacher@school.edu.tw'))
            ->getJson("/api/v1/teacher/courses/{$course->id}/question-records")
            ->assertNotFound();
    }

    public function test_student_can_list_and_show_own_question_records(): void
    {
        $course = $this->yingCourse();
        $question = $this->makeChoiceQuestion($course);
        $correct = $question->options()->where('is_answer', true)->firstOrFail();

        $submit = $this->withToken($this->studentToken())
            ->postJson("/api/v1/student/questions/{$question->id}/submit", [
                'option_id' => $correct->id,
            ])
            ->assertOk();
        $recordId = (int) $submit->json('record.id');

        $this->withToken($this->studentToken())
            ->getJson("/api/v1/student/courses/{$course->id}/question-records")
            ->assertOk()
            ->assertJsonCount(1, 'records')
            ->assertJsonPath('records.0.id', $recordId)
            ->assertJsonPath('records.0.question_id', $question->id)
            ->assertJsonPath('records.0.question_title', $question->title)
            ->assertJsonPath('records.0.system_status', QuestionRecord::STATUS_CORRECT)
            ->assertJsonMissingPath('records.0.bloom_id')
            ->assertJsonMissingPath('records.0.question_bloom_id')
            ->assertJsonMissingPath('records.0.expected_output')
            ->assertJsonMissingPath('records.0.reference_answer');

        $this->withToken($this->studentToken())
            ->getJson("/api/v1/student/courses/{$course->id}/question-records?question_id={$question->id}")
            ->assertOk()
            ->assertJsonCount(1, 'records');

        $this->withToken($this->studentToken())
            ->getJson("/api/v1/student/question-records/{$recordId}")
            ->assertOk()
            ->assertJsonPath('record.id', $recordId)
            ->assertJsonPath('record.question_type', Question::TYPE_CHOICE)
            ->assertJsonMissingPath('record.expected_output');
    }

    public function test_student_cannot_list_records_for_unenrolled_course(): void
    {
        $course = Course::query()->where('name', '網際系統設計')->where('class_name', '資管')->firstOrFail();

        $this->withToken($this->studentToken())
            ->getJson("/api/v1/student/courses/{$course->id}/question-records")
            ->assertNotFound();
    }

    public function test_teacher_cannot_submit_student_question(): void
    {
        $question = $this->makeChoiceQuestion($this->yingCourse());

        $this->withToken($this->loginToken('teacher2@school.edu.tw'))
            ->postJson("/api/v1/student/questions/{$question->id}/submit", [
                'option_id' => 1,
            ])
            ->assertForbidden();
    }

    private function yingCourse(): Course
    {
        return Course::query()->where('name', '網際系統設計')->where('class_name', '資應')->firstOrFail();
    }

    private function makeChoiceQuestion(Course $course): Question
    {
        $question = $this->makeQuestion($course, Question::TYPE_CHOICE, 'PHP 變數');
        QuestionOption::query()->create([
            'question_id' => $question->id,
            'title' => 'A',
            'description' => '變數用來存放資料',
            'is_answer' => true,
            'solo' => QuestionOption::SOLO_CORRECT,
        ]);
        QuestionOption::query()->create([
            'question_id' => $question->id,
            'title' => 'B',
            'description' => '這不是正解',
            'is_answer' => false,
            'solo' => QuestionOption::SOLO_WRONG,
        ]);

        return $question->load('options');
    }

    private function makeDebugQuestion(Course $course): Question
    {
        $question = $this->makeQuestion($course, Question::TYPE_DEBUG, '找出語法錯誤');
        QuestionSubAnswer::query()->create([
            'question_id' => $question->id,
            'sub_id' => 3,
            'answer' => '$name = "Ada";',
            'description' => '漏了錢字號',
            'solo' => QuestionSubAnswer::SOLO_CORRECT,
        ]);

        return $question->load('subAnswers');
    }

    private function makeCodingQuestion(Course $course, bool $showExample = false): Question
    {
        $question = $this->makeQuestion($course, Question::TYPE_CODING, '輸出 hello', $showExample);
        $question->update([
            'starter_code' => '$a = 10;',
            'expected_output' => '30',
            'reference_answer' => 'echo $a + $b;',
        ]);

        return $question->fresh();
    }

    private function makeQuestion(Course $course, string $type, string $title, bool $showExample = false): Question
    {
        $teacher = Teacher::query()->findOrFail($course->teacher_id);
        $question = Question::query()->create([
            'course_id' => $course->id,
            'teacher_id' => $teacher->id,
            'title' => $title,
            'type' => $type,
            'question_content' => $title.' 的題幹',
            'bloom_id' => 'B21',
            'description' => '能否辨識 PHP 變數',
            'show_example' => $showExample,
        ]);

        $unit = $this->ensureUnit($course);
        $card = KnowledgeCard::query()->create([
            'unit_id' => $unit->id,
            'course_id' => $course->id,
            'title' => '卡片 '.$title,
            'content' => '內容',
            'example' => '$name = "PHP";',
            'sort_order' => 1,
        ]);
        $card->units()->attach($unit->id);
        $cardIds = [$card->id];

        // 單卡選擇／是非題屬於小試身手，正式練習測試改掛兩張卡
        if (in_array($type, [Question::TYPE_CHOICE, Question::TYPE_TRUE_FALSE], true)) {
            $practiceCard = KnowledgeCard::query()->create([
                'unit_id' => $unit->id,
                'course_id' => $course->id,
                'title' => '練習卡片 '.$title,
                'content' => '內容',
                'example' => '$name = "PHP";',
                'sort_order' => 2,
            ]);
            $practiceCard->units()->attach($unit->id);
            $cardIds[] = $practiceCard->id;
        }

        $question->knowledgeCards()->attach($cardIds);

        // 題目練習要先完成知識卡才能作答
        $student = Student::query()->where('student_no', '1411131000')->first();
        if ($student !== null) {
            foreach ($cardIds as $cardId) {
                KnowledgeCardCompletion::query()->create([
                    'student_id' => $student->id,
                    'course_id' => $course->id,
                    'knowledge_card_id' => $cardId,
                    'method' => KnowledgeCardCompletion::METHOD_QUIZ,
                    'completed_at' => now(),
                ]);
            }
        }

        return $question;
    }

    private function ensureUnit(Course $course): Unit
    {
        $chapter = $course->chapters()->first();
        if ($chapter === null) {
            $chapter = $course->chapters()->create([
                'name' => '測試章節',
                'sort_order' => 1,
            ]);
        }

        $unit = $chapter->units()->first();
        if ($unit === null) {
            $unit = $chapter->units()->create([
                'name' => '測試單元',
                'sort_order' => 1,
                'status' => 'published',
            ]);
        }

        return $unit;
    }

    private function studentToken(): string
    {
        return $this->loginToken('1411131000');
    }

    private function loginToken(string $account): string
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        $response = $this->postJson('/api/v1/auth/login', [
            'account' => $account,
            'password' => self::PASSWORD,
        ]);

        $response->assertOk();

        return $response->json('token');
    }
}
