<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * 公開ページ（CSR：Blade で骨格 HTML を返し、フロント JS が API からデータを描画する画面）のコントローラ。
 * - home()       : SCR-01 ホーム画面（app.js が /api/restaurants.php を 1 リクエスト取得）
 * - restaurant() : SCR-02 レストラン詳細画面（restaurant.js が ?id= の店舗＆レビューを取得）
 * - stats()      : SCR-03 統計ダッシュボード（stats.js が /api/stats.php を 1 リクエスト取得）
 */
class PageController extends Controller
{
    /** SCR-01: ホーム画面（一覧・検索・フィルタ統合） */
    public function home(): View
    {
        return view('home');
    }

    /** SCR-02: レストラン詳細＆レビュー一覧画面 */
    public function restaurant(Request $request): View
    {
        return view('restaurant');
    }

    /** SCR-03: 統計ダッシュボード画面 */
    public function stats(): View
    {
        return view('stats');
    }
}
