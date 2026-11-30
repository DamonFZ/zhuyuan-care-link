<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\ThumbnailController;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/', function () {
    return view('welcome');
});

// 微信小程序静默登录（已在 VerifyCsrfToken 排除 CSRF）
Route::post('/wechat/login', [AuthController::class, 'wechatLogin']);

Route::middleware('wechat.proxy.auth')->group(function () {
    Route::get('/h5/profile', function () {
        $user = Auth::user();
        return response()->json([
            'name' => $user->name,
            'openid' => $user->openid,
            'points' => $user->points,
        ]);
    });
});

// 图片缩略图（懒生成 + 本地缓存），供后台列表等小图场景使用，避免加载原图。
// 路径放 query（?p=）而非 URL 段，避开宝塔 nginx 对图片扩展名的静态 location 拦截，零 nginx 改动。
Route::get('/thumb', [ThumbnailController::class, 'show'])->name('thumb.show');
