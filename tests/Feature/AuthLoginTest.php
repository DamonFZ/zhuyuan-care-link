<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * POST /api/login 登录接口测试
 *
 * 覆盖：
 *   1. 用户名（name）登录成功
 *   2. 用户名登录密码错误 → 401
 *   3. 兼容邮箱登录
 *   4. 兼容 account 别名登录
 *   5. 同名员工账号多个 → 422 提示用邮箱登录
 *   6. 居民账号（无密码）无法登录 → 401
 *   7. 三选一缺账号 → 422
 *
 * 前提：users 表无 username 字段，传 username 时按 users.name 匹配；
 *       查询统一 whereNotNull('password')，排除无密码居民。
 */
class AuthLoginTest extends TestCase
{
    use RefreshDatabase;

    private const PWD = 'secret123';

    private function makeStaff(array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'role'     => User::ROLE_RECYCLER,
            'password' => Hash::make(self::PWD),
        ], $attrs));
    }

    /** 1. 用户名（name）登录成功 */
    public function test_login_by_name_success(): void
    {
        $user = $this->makeStaff(['name' => '张回收', 'email' => 'zhang@test.com']);

        $resp = $this->postJson('/api/login', [
            'username' => '张回收',
            'password' => self::PWD,
        ]);

        $resp->assertStatus(200)
            ->assertJsonPath('code', 200)
            ->assertJsonPath('message', '登录成功')
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.name', '张回收')
            ->assertJsonStructure(['data' => ['token', 'user']]);

        $this->assertNotEmpty($resp->json('data.token'));
    }

    /** 2. 用户名登录，密码错误 → 401 */
    public function test_login_by_name_wrong_password_returns_401(): void
    {
        $this->makeStaff(['name' => '李工', 'email' => 'li@test.com']);

        $this->postJson('/api/login', [
            'username' => '李工',
            'password' => 'wrong-pass',
        ])
            ->assertStatus(401)
            ->assertJsonPath('code', 401)
            ->assertJsonPath('message', '账号或密码错误');
    }

    /** 3. 兼容邮箱登录 */
    public function test_login_by_email_still_works(): void
    {
        $user = $this->makeStaff(['name' => '王操作员', 'email' => 'wang@test.com', 'role' => User::ROLE_OPERATOR]);

        $this->postJson('/api/login', [
            'email'    => 'wang@test.com',
            'password' => self::PWD,
        ])
            ->assertStatus(200)
            ->assertJsonPath('code', 200)
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.role', User::ROLE_OPERATOR);
    }

    /** 4. 兼容 account 别名登录 */
    public function test_login_by_account_alias_works(): void
    {
        $user = $this->makeStaff(['name' => '赵回收', 'email' => 'zhao@test.com']);

        $this->postJson('/api/login', [
            'account'  => 'zhao@test.com',
            'password' => self::PWD,
        ])
            ->assertStatus(200)
            ->assertJsonPath('code', 200)
            ->assertJsonPath('data.user.id', $user->id);
    }

    /** 5. 同名员工账号存在多个 → 422，提示用邮箱登录 */
    public function test_duplicate_name_staff_returns_422(): void
    {
        $this->makeStaff(['name' => '重名员工', 'email' => 'a@test.com']);
        $this->makeStaff(['name' => '重名员工', 'email' => 'b@test.com']);

        $this->postJson('/api/login', [
            'username' => '重名员工',
            'password' => self::PWD,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 422)
            ->assertJsonPath('message', '存在多个同名员工账号，请使用邮箱登录');
    }

    /** 6. 居民账号（password 为 NULL）无法通过此接口登录 → 401 */
    public function test_resident_without_password_cannot_login(): void
    {
        // 居民：微信登录创建，password 为 NULL
        User::factory()->create([
            'name'     => '王居民',
            'role'     => User::ROLE_RESIDENT,
            'password' => null,
        ]);

        $this->postJson('/api/login', [
            'username' => '王居民',
            'password' => 'anything',
        ])
            ->assertStatus(401)
            ->assertJsonPath('code', 401);
    }

    /** 6b. 即使有同名员工，居民同名也不会干扰（whereNotNull 过滤） */
    public function test_resident_same_name_does_not_duplicate_match(): void
    {
        $this->makeStaff(['name' => '陈工', 'email' => 'chen@test.com']);
        User::factory()->create(['name' => '陈工', 'role' => User::ROLE_RESIDENT, 'password' => null]);

        // 只有 1 个员工匹配 → 正常登录，不触发 422
        $this->postJson('/api/login', [
            'username' => '陈工',
            'password' => self::PWD,
        ])
            ->assertStatus(200)
            ->assertJsonPath('code', 200);
    }

    /** 7. 三选一缺账号 → 422 */
    public function test_missing_identifier_returns_422(): void
    {
        $this->postJson('/api/login', ['password' => self::PWD])
            ->assertStatus(422)
            ->assertJsonPath('code', 422);
    }
}
