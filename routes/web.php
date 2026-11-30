<?php

use App\Http\Controllers\AdminExportController;
use App\Http\Controllers\AdminMemberController;
use App\Http\Controllers\AdminReviewController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\FavoriteController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\RestaurantController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\ReviewLikeController;
use App\Http\Controllers\StatsController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes（画面ルート ＆ セッション認証付きフロントエンド API ルート）
|--------------------------------------------------------------------------
| 本アプリは XAMPP サブディレクトリ（/foodlog/）および artisan serve（/）の
| 両環境で同一ルート構成を動作させるため、ルート定義をクロージャにまとめ、
| 末尾でプレフィックスなし / foodlog / foodlog/public の 3 パターンを登録する。
|
| 【重要】フロントエンドからの JSON API（/foodlog/api/*）も web ミドルウェア経由で
| 受けることで、Laravel Session 認証（Auth::user()）と CSRF トークン検証
| （X-CSRF-TOKEN ヘッダ）をすべての更新系 API に自動適用している。
*/

$registerAppRoutes = function () {
    // ── 多言語切替（JP / EN） ──────────────────────────────────────────────
    // Session に選択言語を保存し、直前ページへリダイレクト（SetLocale ミドルウェアが反映）
    Route::get('/locale/{lang}', function (Request $request, string $lang) {
        if (in_array($lang, ['ja', 'en'], true)) {
            $request->session()->put('locale', $lang);
        }
        $back = url()->previous();
        return redirect($back ?: '/foodlog/');
    })->whereIn('lang', ['ja', 'en'])->name('locale.switch');

    // ── 公開画面（未ログインでも閲覧可能） ──────────────────────────────────
    // ※旧PHP版からの互換URL（index.php / restaurant.php / stats.php）も継続サポート
    Route::get('/', [PageController::class, 'home'])->name('home');
    Route::get('/index.php', [PageController::class, 'home']);
    Route::get('/restaurant', [PageController::class, 'restaurant'])->name('restaurant');
    Route::get('/restaurant.php', [PageController::class, 'restaurant']);
    Route::get('/stats', [PageController::class, 'stats'])->name('stats');
    Route::get('/stats.php', [PageController::class, 'stats']);
    // 旧検索画面（SCR-04）は TOP 画面（SCR-01）へ統合したためリダイレクト
    Route::redirect('/search', '/foodlog/');
    Route::redirect('/search.php', '/foodlog/');

    // ── 認証・新規会員登録（ブルートフォース対策として POST にレート制限を設定） ──
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/logout', [AuthController::class, 'showLogout']);

    // ── パスワード再設定（SMTP メール送信・60分有効トークン・5回/分レート制限） ──
    Route::get('/forgot-password', [PasswordResetController::class, 'showForgotForm']);
    Route::post('/forgot-password', [PasswordResetController::class, 'sendResetLink'])->middleware('throttle:5,1');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'showResetForm']);
    Route::post('/reset-password', [PasswordResetController::class, 'resetPassword'])->middleware('throttle:5,1');

    // ── 公開ユーザーレビュー履歴（SCR-12：ニックネーム・統計・レビューのみ公開、PII非表示） ──
    Route::get('/users/{id}', [MemberController::class, 'publicProfile'])->whereNumber('id')->name('users.show');

    // ── 要ログイン領域（未ログイン時は /foodlog/login へ自動リダイレクト） ──
    Route::middleware('auth')->group(function () {
        // 会員向け機能（お気に入り一覧・会員情報確認/編集・パスワード変更）
        Route::get('/favorites', [FavoriteController::class, 'index'])->name('favorites.index');
        Route::get('/member', [MemberController::class, 'show']);
        Route::get('/member/edit', [MemberController::class, 'editProfile']);
        Route::post('/member/edit', [MemberController::class, 'updateProfile']);
        Route::get('/member/password', [MemberController::class, 'editPassword']);
        Route::post('/member/password', [MemberController::class, 'updatePassword']);

        // 管理者専用機能（コントローラ内で member_type === 1 を検証し、非管理者は 403）
        Route::get('/admin/members', [AdminMemberController::class, 'index'])->name('admin.members');
        Route::post('/admin/members/{id}/toggle-status', [AdminMemberController::class, 'toggleStatus'])->whereNumber('id');
        Route::get('/admin/reviews', [AdminReviewController::class, 'index'])->name('admin.reviews');
        Route::post('/admin/reviews/{id}/delete', [AdminReviewController::class, 'destroy'])->whereNumber('id');
        Route::get('/admin/export/restaurants.csv', [AdminExportController::class, 'restaurantsCsv'])->name('admin.export.restaurants');
        Route::get('/admin/export/reviews.csv', [AdminExportController::class, 'reviewsCsv'])->name('admin.export.reviews');
    });

    // ── フロントエンド向け JSON API（web ミドルウェア経由：Session 認証＋CSRF 保護） ──
    Route::prefix('api')->group(function () {
        // レストラン CRUD 互換エンドポイント（?id= の有無と HTTP メソッドで振り分け）
        Route::any('/restaurants.php', function (Request $request, RestaurantController $controller) {
            $id = $request->query('id');
            $method = $request->method();
            if ($method === 'GET') {
                return $id ? $controller->show((int)$id) : $controller->index($request);
            } elseif ($method === 'POST') {
                // multipart/form-data で画像送信する仕様のため、更新も POST ?id={id} で受ける
                return $id ? $controller->update($request, (int)$id) : $controller->store($request);
            } elseif ($method === 'DELETE') {
                return $controller->destroy((int)$id);
            }
            return response()->json(['error' => 'Method not allowed'], 405);
        });

        // レビュー CRUD 互換エンドポイント
        Route::any('/reviews.php', function (Request $request, ReviewController $controller) {
            $id = $request->query('id');
            $method = $request->method();
            if ($method === 'GET') {
                return $controller->index($request);
            } elseif ($method === 'POST') {
                return $id ? $controller->update($request, (int)$id) : $controller->store($request);
            } elseif ($method === 'DELETE') {
                return $controller->destroy((int)$id);
            }
            return response()->json(['error' => 'Method not allowed'], 405);
        });

        // RESTful 形式のエイリアスルート
        Route::get('/restaurants', [RestaurantController::class, 'index']);
        Route::get('/restaurants/{id}', [RestaurantController::class, 'show']);
        Route::post('/restaurants', [RestaurantController::class, 'store']);
        Route::post('/restaurants/{id}', [RestaurantController::class, 'update']);
        Route::delete('/restaurants/{id}', [RestaurantController::class, 'destroy']);

        Route::get('/reviews', [ReviewController::class, 'index']);
        Route::post('/reviews', [ReviewController::class, 'store']);
        Route::post('/reviews/{id}', [ReviewController::class, 'update']);
        Route::delete('/reviews/{id}', [ReviewController::class, 'destroy']);

        // お気に入りトグル / レビュー「役に立った」トグル / 統計SQL一括集計API
        Route::post('/favorites.php', [FavoriteController::class, 'toggle']);
        Route::post('/favorites', [FavoriteController::class, 'toggle']);
        Route::post('/review-likes.php', [ReviewLikeController::class, 'toggle']);
        Route::post('/review-likes', [ReviewLikeController::class, 'toggle']);
        Route::get('/stats.php', [StatsController::class, 'index']);
        Route::get('/stats', [StatsController::class, 'index']);
    });
};

// ルート直下（php artisan serve 等で http://localhost:8000/ にアクセス時）
$registerAppRoutes();

// foodlog プレフィックス付き（http://localhost/foodlog/public/ にアクセス時）
Route::prefix('foodlog')->group($registerAppRoutes);
Route::prefix('foodlog/public')->group($registerAppRoutes);
