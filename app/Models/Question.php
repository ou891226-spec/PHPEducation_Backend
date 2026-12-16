<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Question extends Model
{
    public const TYPE_CHOICE = 'choice';

    public const TYPE_TRUE_FALSE = 'true_false';

    public const TYPE_FILL = 'fill';

    public const TYPE_DEBUG = 'debug';

    public const TYPE_INTERPRET = 'interpret';

    public const TYPE_CODING = 'coding';

    public const TYPES = [
        self::TYPE_CHOICE,
        self::TYPE_TRUE_FALSE,
        self::TYPE_FILL,
        self::TYPE_DEBUG,
        self::TYPE_INTERPRET,
        self::TYPE_CODING,
    ];

    public const OPTION_TYPES = [
        self::TYPE_CHOICE,
        self::TYPE_TRUE_FALSE,
    ];

    public const SUB_ANSWER_TYPES = [
        self::TYPE_FILL,
        self::TYPE_DEBUG,
        self::TYPE_INTERPRET,
    ];

    protected $fillable = [
        'course_id',
        'teacher_id',
        'title',
        'type',
        'question_content',
        'bloom_id',
        'description',
        'show_example',
        'starter_code',
        'expected_output',
        'reference_answer',
        'solo',
    ];

    protected function casts(): array
    {
        return [
            'show_example' => 'boolean',
            'solo' => 'integer',
        ];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    public function knowledgeCards(): BelongsToMany
    {
        return $this->belongsToMany(KnowledgeCard::class, 'question_knowledge_cards')
            ->withTimestamps();
    }

    /**
     * 知識卡只要掛到未發布單元，這題就不給學生看。
     */
    public function scopeOpenToStudents(Builder $query): Builder
    {
        return $query->whereDoesntHave('knowledgeCards', function (Builder $cards) {
            $cards->where(function (Builder $cards) {
                $closed = fn (Builder $units) => $units->where('status', '!=', 'published');
                $cards->whereHas('unit', $closed)->orWhereHas('units', $closed);
            });
        });
    }

    public function bloom(): BelongsTo
    {
        return $this->belongsTo(Bloom::class, 'bloom_id');
    }

    public function options(): HasMany
    {
        return $this->hasMany(QuestionOption::class);
    }

    public function subAnswers(): HasMany
    {
        return $this->hasMany(QuestionSubAnswer::class)->orderBy('sub_id');
    }

    public function usesOptions(): bool
    {
        return in_array($this->type, self::OPTION_TYPES, true);
    }

    public function usesSubAnswers(): bool
    {
        return in_array($this->type, self::SUB_ANSWER_TYPES, true);
    }

    public function records(): HasMany
    {
        return $this->hasMany(QuestionRecord::class);
    }

    /**
     * 整題全對時的 SOLO（Bloom × SOLO 評量準則）：
     * 選擇／是非照正解選項；填空依第一格；解讀／除錯依子答案；實作依題目標註；都沒設時解讀／除錯／實作為 S4。
     */
    public function fullCorrectSolo(): int
    {
        return match ($this->type) {
            self::TYPE_CHOICE, self::TYPE_TRUE_FALSE => (int) ($this->options->firstWhere('is_answer', true)?->solo
                ?: Bloom::defaultCorrectSolo($this->bloom_id)),
            // 填空全對時，以第一個子答案設定的 SOLO 作為整題層級。
            self::TYPE_FILL => (int) ($this->subAnswers->first()?->solo ?: Bloom::defaultCorrectSolo($this->bloom_id)),
            self::TYPE_INTERPRET => (int) ($this->subAnswers->first()?->solo ?: QuestionRecord::SOLO_RELATIONAL),
            self::TYPE_DEBUG => (int) ($this->subAnswers->max('solo') ?: QuestionRecord::SOLO_RELATIONAL),
            self::TYPE_CODING => (int) ($this->solo ?: QuestionRecord::SOLO_RELATIONAL),
            default => QuestionRecord::SOLO_RELATIONAL,
        };
    }
}
