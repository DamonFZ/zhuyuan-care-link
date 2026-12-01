<?php

namespace App\Http\Requests\Api;

class LoginRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            // 支持 username（用户名/姓名）、email、account 三选一登录，向后兼容
            "username" => "required_without_all:email,account|nullable|string|max:100",
            "email"    => "required_without_all:username,account|nullable|string|email",
            "account"  => "required_without_all:username,email|nullable|string",
            "password" => "required|string",
        ];
    }

    public function messages(): array
    {
        return [
            "username.required_without_all" => "请输入用户名或邮箱",
            "email.required_without_all"    => "请输入用户名或邮箱",
            "account.required_without_all"  => "请输入用户名或邮箱",
            "password.required"             => "请输入密码",
        ];
    }
}
