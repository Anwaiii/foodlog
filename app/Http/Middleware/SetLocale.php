<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * リクエストごとに表示言語（ja / en）をセッションから復元して適用するミドルウェア。
 * Kernel.php の web グループ（StartSession 直後）に登録されており、
 * Blade の __('...') および layouts/app.blade.php 内の window.I18N 辞書供給に連動する。
 */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        // セッション未設定時は config/app.php のデフォルト（ja）を使用
        $locale = $request->session()->get('locale', config('app.locale', 'ja'));
        // 許可リスト外（不正値）は強制的に ja へフォールバック
        if (!in_array($locale, ['ja', 'en'], true)) {
            $locale = 'ja';
        }
        App::setLocale($locale);

        return $next($request);
    }
}
