<?php

namespace App\Services;
use App\Mail\StudentPasswordReset;
use App\Mail\TeacherPasswordReset;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use App\Exceptions\StudentLoginClosedException;
use App\Exceptions\UnauthorizedLoginException;
use App\Models\Admin;
use App\Models\SiteSetting;
use App\Models\Student;
use App\Models\Teacher;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * 認證核心業務邏輯服務
 * 
 * 負責多身分使用者驗證、Token 發行與銷毀、密碼重設郵件發送及密碼修改。
 */
class AuthService
{
    public const RESET_TYPE_STUDENT = 'student';

    public const RESET_TYPE_TEACHER = 'teacher';

    /** 重設驗證碼有效分鐘數 */
    public const RESET_OTP_MINUTES = 15;

    /** @deprecated 請改用 RESET_OTP_MINUTES */
    public const RESET_LINK_MINUTES = self::RESET_OTP_MINUTES;

    public const RESET_OTP_LENGTH = 6;

    public function __construct(
        private readonly UserFormatterService $userFormatter,
    ) {}

    /**
     * 執行使用者登入驗證
     *
     * @param string $account 登入帳號（管理者帳號 / 教師帳號 / 學生學號或信箱）
     * @param string $password 明文密碼
     * @return array{token: string, token_type: string, user: array}
     * @throws UnauthorizedLoginException 當帳號不存在或密碼錯誤時拋出
     */
    public function login(string $account, string $password): array
    {
        $authenticatable = $this->findAuthenticatable($account);

        if ($authenticatable === null || ! Hash::check($password, $authenticatable->getAuthPassword())) {
            throw new UnauthorizedLoginException();
        }

        if ($authenticatable instanceof Student && ! SiteSetting::studentLoginEnabled()) {
            throw new StudentLoginClosedException();
        }

        $token = $authenticatable->createToken('auth')->plainTextToken;

        return [
            'token' => $token,
            'token_type' => 'Bearer',
            'user' => $this->userFormatter->format($authenticatable),
        ];
    }

    /**
     * 登出並刪除當前使用的 Access Token
     *
     * @param Authenticatable $authenticatable
     * @return void
     */
    public function logout(Authenticatable $authenticatable): void
    {
        $token = $authenticatable->currentAccessToken();

        if ($token !== null) {
            $token->delete();
        }
    }

    /**
     * 格式化並回傳當前登入者資訊
     *
     * @param Authenticatable $authenticatable
     * @return array
     */
    public function me(Authenticatable $authenticatable): array
    {
        return $this->userFormatter->format($authenticatable);
    }

    /**
     * 已登入使用者修改密碼（通用於 Admin, Teacher, Student）
     *
     * @param Authenticatable $user 當前登入的使用者實例
     * @param string $currentPassword 使用者輸入的舊密碼
     * @param string $newPassword 使用者設定的新密碼
     * @return void
     * @throws ValidationException 當目前密碼驗證錯誤時拋出
     */
    public function changePassword(Authenticatable $user, string $currentPassword, string $newPassword): void
    {
        if (! Hash::check($currentPassword, $user->getAuthPassword())) {
            throw ValidationException::withMessages([
                'current_password' => ['目前密碼不正確'],
            ]);
        }

        // Eloquent Model 內建 'hashed' cast 會自動處理雜湊
        $user->update([
            'password' => $newPassword,
        ]);
    }

    /**
     * 學生忘記密碼：寄一次性驗證碼到學生綁定信箱（信內不附前端連結，避免學校擋 vercel）
     *
     * @param string $studentNo 學生學號或信箱
     * @return void
     * @throws ValidationException 當查無該學生時拋出
     */
    public function studentForgotPassword(string $studentNo): void
    {
        $student = $this->findStudentByAccountInput($studentNo);

        if ($student === null) {
            throw ValidationException::withMessages([
                'student_no' => ['學生帳號不存在'],
            ]);
        }

        Mail::to($student->email)->send(new StudentPasswordReset(
            studentName: $student->name,
            studentAccount: $student->student_no,
            otp: $this->createResetOtp(self::RESET_TYPE_STUDENT, $student->id),
            expiresInMinutes: self::RESET_OTP_MINUTES,
        ));
    }

    /**
     * 教師忘記密碼：寄一次性驗證碼到教師信箱
     *
     * @param string $teacherAccount 教師登入帳號
     * @return void
     * @throws ValidationException 當查無該教師時拋出
     */
    public function teacherForgotPassword(string $teacherAccount): void
    {
        $teacher = Teacher::query()
            ->where('account', $teacherAccount)
            ->first();

        if ($teacher === null) {
            throw ValidationException::withMessages([
                'teacher_account' => ['教師帳號不存在'],
            ]);
        }

        Mail::to($teacher->email)->send(new TeacherPasswordReset(
            teacherName: $teacher->name,
            teacherAccount: $teacher->account,
            otp: $this->createResetOtp(self::RESET_TYPE_TEACHER, $teacher->id),
            expiresInMinutes: self::RESET_OTP_MINUTES,
        ));
    }

    /**
     * 以信中驗證碼設定新密碼
     *
     * 驗證碼只能用一次；成功後登出該帳號所有裝置，舊密碼失效。
     *
     * @param string $type student 或 teacher
     * @param string $account 學號／學生信箱或教師帳號
     * @param string $otp 信中 6 碼驗證碼
     * @param string $newPassword 新密碼
     * @return void
     * @throws ValidationException 當驗證碼無效或已過期時拋出
     */
    public function resetPasswordWithOtp(string $type, string $account, string $otp, string $newPassword): void
    {
        $otp = preg_replace('/\s+/', '', $otp) ?? '';

        DB::transaction(function () use ($type, $account, $otp, $newPassword) {
            $user = $type === self::RESET_TYPE_STUDENT
                ? $this->findStudentByAccountInput($account)
                : Teacher::query()->where('account', trim($account))->first();

            if ($user === null) {
                throw ValidationException::withMessages([
                    'otp' => ['驗證碼無效或已過期，請重新申請忘記密碼'],
                ]);
            }

            $link = DB::table('password_reset_links')
                ->where('user_type', $type)
                ->where('user_id', $user->id)
                ->where('token_hash', hash('sha256', $otp))
                ->lockForUpdate()
                ->first();

            if ($link === null || now()->greaterThan($link->expires_at)) {
                throw ValidationException::withMessages([
                    'otp' => ['驗證碼無效或已過期，請重新申請忘記密碼'],
                ]);
            }

            $user->update(['password' => $newPassword]);
            $user->tokens()->delete();

            DB::table('password_reset_links')
                ->where('user_type', $type)
                ->where('user_id', $user->id)
                ->delete();
        });
    }

    /**
     * 產生一次性 6 碼驗證碼；同一帳號舊驗證碼一併作廢。只存 SHA-256。
     */
    private function createResetOtp(string $type, int $userId): string
    {
        $otp = str_pad((string) random_int(0, 10 ** self::RESET_OTP_LENGTH - 1), self::RESET_OTP_LENGTH, '0', STR_PAD_LEFT);

        DB::transaction(function () use ($type, $userId, $otp) {
            DB::table('password_reset_links')
                ->where('user_type', $type)
                ->where('user_id', $userId)
                ->delete();

            DB::table('password_reset_links')->insert([
                'user_type' => $type,
                'user_id' => $userId,
                'token_hash' => hash('sha256', $otp),
                'expires_at' => now()->addMinutes(self::RESET_OTP_MINUTES),
                'created_at' => now(),
            ]);
        });

        return $otp;
    }

    private function findStudentByAccountInput(string $studentNo): ?Student
    {
        $studentNo = trim($studentNo);
        $normalized = $this->normalizedStudentNo($studentNo);

        return Student::query()
            ->where('student_no', $normalized)
            ->orWhere('student_no', $studentNo)
            ->orWhere('email', $studentNo)
            ->orWhere('email', Student::emailFromStudentNo($normalized))
            ->first();
    }

    /**
     * 根據帳號查詢對應的可認證主體 (Authenticatable)
     * 
     * 查詢順序：
     * 1. admins 資料表 (account 欄位)
     * 2. teachers 資料表 (account 欄位)
     * 3. students 資料表 (先比對學號，再比對 email；學生信箱可自訂，不一定是學號組成的校園信箱)
     *
     * @param string $account 登入識別字串
     * @return Authenticatable|null
     */
    private function findAuthenticatable(string $account): ?Authenticatable
    {
        $admin = Admin::query()->where('account', $account)->first();
        if ($admin !== null) {
            return $admin;
        }

        $teacher = Teacher::query()->where('account', $account)->first();
        if ($teacher !== null) {
            return $teacher;
        }

        if (! str_contains($account, '@')) {
            $student = Student::query()->where('student_no', ltrim($account, 'Ss'))->first();
            if ($student !== null) {
                return $student;
            }
        }

        return Student::query()->where('email', Student::emailFromStudentNo($account))->first();
    }

    private function normalizedStudentNo(string $input): string
    {
        if (str_contains($input, '@')) {
            $input = explode('@', $input)[0];
        }

        return ltrim($input, 'Ss');
    }
}
