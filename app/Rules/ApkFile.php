<?php

namespace App\Rules;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * 校验上传文件扩展名为 .apk。
 *
 * 背景：Linux/PHP 对 .apk 的 MIME 识别常为 application/zip / java-archive /
 * octet-stream，因此不能依赖单一 MIME；转而校验客户端原始文件名以 .apk 结尾。
 *
 * 注意：必须实现为可调用规则对象（而非闭包）。Filament v3 的 rules() 会把
 * Closure 当作"可求值闭包"经容器解析，闭包中的 $attribute 形参会触发
 * BindingResolutionException（"unresolvable"）。
 */
class ApkFile implements ValidationRule
{
    public function validate(string $attribute, mixed $value, \Closure $fail): void
    {
        if ($value instanceof UploadedFile) {
            $name = $value->getClientOriginalName();
        } elseif (is_string($value) && $value !== '') {
            // 保存阶段 FileUpload 的值为已存储的相对路径字符串
            $name = $value;
        } else {
            return;
        }

        if (! str_ends_with(strtolower((string) $name), '.apk')) {
            $fail('仅支持上传 .apk 格式的安装包');
        }
    }
}
