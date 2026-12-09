<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\StatsController;
use App\Http\Controllers\Api\V1\StudentLoginSettingController;
use App\Http\Controllers\Api\V1\Student\KnowledgeCardQuizController as StudentKnowledgeCardQuizController;
use App\Http\Controllers\Api\V1\Student\MaterialController as StudentMaterialController;
use App\Http\Controllers\Api\V1\Student\QuestionController as StudentQuestionController;
use App\Http\Controllers\Api\V1\Teacher\ChapterController;
use App\Http\Controllers\Api\V1\Teacher\CourseController;
use App\Http\Controllers\Api\V1\Teacher\EditorImageController;
use App\Http\Controllers\Api\V1\Teacher\KnowledgeCardController;
use App\Http\Controllers\Api\V1\Teacher\MaterialGraphController;
use App\Http\Controllers\Api\V1\Teacher\MaterialImportController;
use App\Http\Controllers\Api\V1\Teacher\MaterialTemplateController;
use App\Http\Controllers\Api\V1\Teacher\StudentRosterTemplateController;
use App\Http\Controllers\Api\V1\Teacher\QuestionController as TeacherQuestionController;
use App\Http\Controllers\Api\V1\Teacher\QuestionRecordController;
use App\Http\Controllers\Api\V1\Teacher\StatsController as TeacherStatsController;
use App\Http\Controllers\Api\V1\Teacher\UnitController;
use Illuminate\Support\Facades\Route;

use App\Http\Controllers\TeacherApplicationController;
use App\Http\Controllers\TeacherApprovementController;
use App\Http\Controllers\StudentAccountApplicationController;
use App\Http\Controllers\StudentApprovementController;
use App\Http\Controllers\Api\V1\Student\CodingExecuteController;
use App\Http\Controllers\Api\V1\CodingGradingCompatibilityController;

Route::prefix('v1')->group(function () {

    // -------------------------------------------------------------------------
    // 認證與帳號申請公開路由 (無需 Token)
    // -------------------------------------------------------------------------
    Route::post('/teacher-applications', [TeacherApplicationController::class, 'store']);
    Route::post('/teacher/student-applications', [StudentAccountApplicationController::class, 'store']);

    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/student/forgot-password', [AuthController::class, 'studentForgotPassword'])->middleware('throttle:5,1');
    Route::post('/auth/teacher/forgot-password', [AuthController::class, 'teacherForgotPassword'])->middleware('throttle:5,1');
    Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,1');
    
    // -------------------------------------------------------------------------
    // 已認證受保護路由 (需 Bearer Token)
    // -------------------------------------------------------------------------
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/auth/logout', [AuthController::class, 'logout']);

        Route::middleware('student.login')->group(function () {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/change-password', [AuthController::class, 'changePassword']);
        Route::get('/dashboard', [DashboardController::class, 'show']);

        Route::middleware('role:admin')->group(function () {
            Route::get('/student-login', [StudentLoginSettingController::class, 'show']);
            Route::put('/student-login', [StudentLoginSettingController::class, 'update']);
            Route::get('/stats', [StatsController::class, 'show']);
            Route::get('/courses', [StudentAccountApplicationController::class, 'courses']);
            Route::get('/teacher-applications', [TeacherApplicationController::class, 'index']);
            Route::get('/student-applications', [StudentAccountApplicationController::class, 'index']);
            Route::post('/student-applications/approve', [StudentApprovementController::class, 'approveSelected']);
            Route::post('/teacher-applications/{id}/approve', [TeacherApprovementController::class, 'approve']);
            Route::post('/teacher/student-applications/{id}/approve', [StudentApprovementController::class, 'approve']);
        });

        Route::middleware('role:teacher')->prefix('teacher')->group(function () {
            Route::apiResource('courses', CourseController::class)->parameters([
                'courses' => 'courseId',
            ]);

            Route::get('materials/template', [MaterialTemplateController::class, 'download']);
            Route::post('upload-image', [EditorImageController::class, 'store']);
            Route::get('student-applications/template', [StudentRosterTemplateController::class, 'download']);
            Route::get('students/lookup', [StudentAccountApplicationController::class, 'lookupStudent']);
            Route::post('courses/{courseId}/materials/import/preview', [MaterialImportController::class, 'preview']);
            Route::post('courses/{courseId}/materials/import', [MaterialImportController::class, 'store']);
            Route::get('courses/{courseId}/tree', [MaterialGraphController::class, 'courseTree']);
            Route::get('courses/{courseId}/student-applications', [StudentAccountApplicationController::class, 'indexForCourse']);
            Route::post('courses/{courseId}/student-applications', [StudentAccountApplicationController::class, 'storeOneForCourse']);
            Route::put('courses/{courseId}/student-applications/{itemId}', [StudentAccountApplicationController::class, 'updateForCourse']);
            Route::delete('courses/{courseId}/student-applications/{itemId}', [StudentAccountApplicationController::class, 'destroyForCourse']);

            Route::get('courses/{courseId}/knowledge-cards', [KnowledgeCardController::class, 'indexForCourse']);
            Route::get('courses/{courseId}/chapters', [ChapterController::class, 'index']);
            Route::post('courses/{courseId}/chapters', [ChapterController::class, 'store']);
            Route::put('chapters/{chapterId}', [ChapterController::class, 'update']);
            Route::delete('chapters/{chapterId}', [ChapterController::class, 'destroy']);

            Route::get('chapters/{chapterId}/units', [UnitController::class, 'index']);
            Route::post('chapters/{chapterId}/units', [UnitController::class, 'store']);
            Route::put('units/{unitId}', [UnitController::class, 'update']);
            Route::delete('units/{unitId}', [UnitController::class, 'destroy']);
            Route::get('units/{unitId}/graph', [MaterialGraphController::class, 'unitGraph']); // 教師端取得單一單元圖譜

            Route::get('units/{unitId}/knowledge-cards', [KnowledgeCardController::class, 'index']);
            Route::post('units/{unitId}/knowledge-cards', [KnowledgeCardController::class, 'store']);
            Route::put('knowledge-cards/{cardId}', [KnowledgeCardController::class, 'update']);
            Route::delete('knowledge-cards/{cardId}', [KnowledgeCardController::class, 'destroy']);

            Route::get('blooms', [TeacherQuestionController::class, 'blooms']);
            Route::get('solos', [TeacherQuestionController::class, 'solos']); // SOLO 層級列表
            Route::get('courses/{courseId}/questions', [TeacherQuestionController::class, 'index']);
            Route::post('courses/{courseId}/questions', [TeacherQuestionController::class, 'store']);
            Route::get('questions/{questionId}', [TeacherQuestionController::class, 'show']);
            Route::put('questions/{questionId}', [TeacherQuestionController::class, 'update']);
            Route::delete('questions/{questionId}', [TeacherQuestionController::class, 'destroy']);

            Route::get('courses/{courseId}/question-records', [QuestionRecordController::class, 'index']);
            Route::put('question-records/{recordId}', [QuestionRecordController::class, 'update']);
            Route::post('question-records/{recordId}/grade', [QuestionRecordController::class, 'grade']);

            Route::get('courses/{courseId}/stats/bloom', [TeacherStatsController::class, 'bloom']);
            Route::get('courses/{courseId}/stats/solo', [TeacherStatsController::class, 'solo']);
            Route::get('courses/{courseId}/stats/student-solo', [TeacherStatsController::class, 'studentSolo']);
        });

        Route::middleware('role:student')->prefix('student')->group(function () {
            Route::post('coding-execute', [CodingExecuteController::class, 'execute']);
            Route::get('courses/{courseId}/graph', [StudentMaterialController::class, 'graph']);
            Route::get('courses/{courseId}/chapters', [StudentMaterialController::class, 'chapters']);
            Route::get('chapters/{chapterId}/units', [StudentMaterialController::class, 'units']);
            Route::get('units/{unitId}/knowledge-cards', [StudentMaterialController::class, 'knowledgeCards']);
            Route::get('units/{unitId}/graph', [StudentMaterialController::class, 'unitGraph']); // 學生端取得單一單元圖譜
            Route::get('courses/{courseId}/learning-progress', [StudentKnowledgeCardQuizController::class, 'progress']);
            Route::get('courses/{courseId}/learning-analytics', [StudentKnowledgeCardQuizController::class, 'analytics']);
            Route::get('courses/{courseId}/knowledge-cards/{cardId}/quiz', [StudentKnowledgeCardQuizController::class, 'show']);
            Route::post('courses/{courseId}/knowledge-cards/{cardId}/quiz/questions/{questionId}', [StudentKnowledgeCardQuizController::class, 'submit']);
            Route::post('courses/{courseId}/knowledge-cards/{cardId}/read', [StudentKnowledgeCardQuizController::class, 'read']);
            Route::get('courses/{courseId}/questions', [StudentQuestionController::class, 'index']);
            Route::get('questions/{questionId}', [StudentQuestionController::class, 'show']);
            Route::post('questions/{questionId}/submit', [StudentQuestionController::class, 'submit']);
            Route::get('courses/{courseId}/question-records', [StudentQuestionController::class, 'records']);
            Route::get('question-records/{recordId}', [StudentQuestionController::class, 'showRecord']);
        });
        });
    });

    // -------------------------------------------------------------------------
    // 程式題即時執行與 AI 批改相容路由 (相容 PHPEducation_AI 前端)
    // -------------------------------------------------------------------------
    Route::post('/coding-execute', [CodingGradingCompatibilityController::class, 'execute']);
    Route::post('/coding-submissions', [CodingGradingCompatibilityController::class, 'submit']);
    Route::get('/coding-records/{record}', [CodingGradingCompatibilityController::class, 'show']);
});

// 根路徑相容路由 (相容未帶 /v1 之呼叫)
Route::post('/auth/login', [AuthController::class, 'login']);
Route::post('/coding-execute', [CodingGradingCompatibilityController::class, 'execute']);
Route::post('/coding-submissions', [CodingGradingCompatibilityController::class, 'submit']);
Route::get('/coding-records/{record}', [CodingGradingCompatibilityController::class, 'show']);
Route::post('/coding-records/{record}/grade', [CodingGradingCompatibilityController::class, 'grade']);

// CI/CD 測試路由，僅用於確認部署是否成功
Route::get('/cicd-test', function () {
    return response()->json([
        'message' => 'CI/CD deployment works!',
        'version' => 'v1.0.1',
        'server_time' => now()->format('Y-m-d H:i:s'),
        'timezone' => config('app.timezone'),
    ]);
});