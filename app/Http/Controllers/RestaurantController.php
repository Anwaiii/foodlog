<?php

namespace App\Http\Controllers;

use App\Models\Favorite;
use App\Models\Restaurant;
use App\Models\Review;
use App\Services\ImageOptimizer;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

/**
 * レストラン（店舗）CRUD API コントローラ（/foodlog/api/restaurants.php）。
 *
 * 【権限ルール】
 * - GET（一覧 index / 詳細 show）: 未ログイン含む全員が閲覧可能。
 * - POST（追加 store / 更新 update）および DELETE（削除 destroy）:
 *   管理者（member_type = 1）のみ許可（未認証 401 / 非管理者 403）。
 *
 * 【パフォーマンス最適化】
 * - index() はトップ画面の「31回通信 → 1回通信」を実現するため、
 *   レビュー検索用テキスト（review_search_text）を 1 クエリで集約して同時返却する。
 */
class RestaurantController extends Controller
{
    private string $uploadDir;
    private string $uploadPath = 'assets/images/';

    public function __construct()
    {
        $this->uploadDir = public_path('assets/images/');
    }

    /** 管理者認可チェック。NG の場合は 401 または 403 の JsonResponse を返す */
    private function requireAdmin(): ?JsonResponse
    {
        if (!Auth::check()) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        if (!Auth::user()->isAdmin()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }
        return null;
    }

    /**
     * 全レストラン一覧を返却（SCR-01 トップ画面用）。
     * 店舗基本情報＋レビュー件数・平均評価・最新レビュー日・自分のお気に入り状態・検索用テキストを含む。
     */
    public function index(Request $request): JsonResponse
    {
        $userFavIds = Auth::check()
            ? Favorite::where('member_id', Auth::id())->pluck('restaurant_id')->flip()->all()
            : [];

        // トップ画面の横断キーワード検索用テキストを 1 クエリで集約（N+1 HTTP リクエスト解消）
        $reviewTextMap = [];
        Review::query()
            ->select('restaurant_id', 'order_details', 'impression')
            ->get()
            ->each(function ($rv) use (&$reviewTextMap) {
                $rid = (int) $rv->restaurant_id;
                $chunk = trim(($rv->order_details ?? '') . ' ' . ($rv->impression ?? ''));
                if ($chunk !== '') {
                    $reviewTextMap[$rid][] = $chunk;
                }
            });

        $restaurants = Restaurant::query()
            ->withCount(['reviews', 'favorites'])
            ->withAvg('reviews as avg_rating', 'rating')
            ->withMax('reviews as latest_date', 'date')
            ->orderBy('created_at', 'ASC')
            ->get()
            ->map(function ($r) use ($userFavIds, $reviewTextMap) {
                $data = $r->toArray();
                $data['review_count']       = $r->reviews_count;
                $data['avg_rating']         = $r->avg_rating ? round((float)$r->avg_rating, 1) : 0;
                $data['favorites_count']    = $r->favorites_count;
                $data['is_favorited']       = isset($userFavIds[$r->id]);
                $data['review_search_text'] = isset($reviewTextMap[$r->id])
                    ? implode(' ', $reviewTextMap[$r->id])
                    : '';
                return $data;
            });

        return response()->json($restaurants);
    }

    /** 特定 1 店舗の詳細情報を返却（SCR-02 詳細画面用：1件のみ軽量取得） */
    public function show(int $id): JsonResponse
    {
        $restaurant = Restaurant::query()
            ->withCount(['reviews', 'favorites'])
            ->withAvg('reviews as avg_rating', 'rating')
            ->withMax('reviews as latest_date', 'date')
            ->where('id', $id)
            ->first();

        if (!$restaurant) {
            return response()->json(['error' => 'Restaurant not found'], 404);
        }

        $data = $restaurant->toArray();
        $data['review_count']    = $restaurant->reviews_count;
        $data['avg_rating']      = $restaurant->avg_rating ? round((float)$restaurant->avg_rating, 1) : 0;
        $data['favorites_count'] = $restaurant->favorites_count;
        $data['is_favorited']    = Auth::check()
            ? Favorite::where('member_id', Auth::id())->where('restaurant_id', $restaurant->id)->exists()
            : false;

        return response()->json($data);
    }

    /** レストラン新規登録（管理者専用・画像自動圧縮対応） */
    public function store(Request $request): JsonResponse
    {
        if ($err = $this->requireAdmin()) return $err;

        $validated = $request->validate([
            'name'        => 'required|string|max:50',
            'category'    => 'required|string|max:30',
            'area'        => 'nullable|string|max:50',
            'price_range' => 'nullable|string|max:30',
            'description' => 'nullable|string|max:200',
            'address'     => 'nullable|string|max:100',
            'image'       => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:10240',
        ]);

        $imagePath = $this->handleUpload($request);

        $restaurant = Restaurant::create([
            'name'        => $validated['name'],
            'category'    => $validated['category'],
            'area'        => ($validated['area'] ?? '') !== '' ? trim($validated['area']) : null,
            'price_range' => ($validated['price_range'] ?? '') !== '' ? trim($validated['price_range']) : null,
            'description' => $validated['description'] ?? '',
            'address'     => $validated['address'] ?? null,
            'image'       => $imagePath,
        ]);

        return $this->show($restaurant->id);
    }

    /** レストラン情報更新（管理者専用・画像未選択時は既存画像を維持） */
    public function update(Request $request, int $id): JsonResponse
    {
        if ($err = $this->requireAdmin()) return $err;

        $restaurant = Restaurant::find($id);
        if (!$restaurant) {
            return response()->json(['error' => 'Restaurant not found'], 404);
        }

        $validated = $request->validate([
            'name'        => 'required|string|max:50',
            'category'    => 'required|string|max:30',
            'area'        => 'nullable|string|max:50',
            'price_range' => 'nullable|string|max:30',
            'description' => 'nullable|string|max:200',
            'address'     => 'nullable|string|max:100',
            'image'       => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:10240',
        ]);

        $updateData = [
            'name'        => $validated['name'],
            'category'    => $validated['category'],
            'area'        => ($validated['area'] ?? '') !== '' ? trim($validated['area']) : null,
            'price_range' => ($validated['price_range'] ?? '') !== '' ? trim($validated['price_range']) : null,
            'description' => $validated['description'] ?? '',
            'address'     => $validated['address'] ?? null,
        ];

        if ($request->hasFile('image') && $request->file('image')->isValid()) {
            $imagePath = $this->handleUpload($request);
            if ($imagePath) {
                $updateData['image'] = $imagePath;
            }
        }

        $restaurant->update($updateData);

        return $this->show($restaurant->id);
    }

    /** レストラン削除（管理者専用・FK CASCADE で紐づくレビュー/お気に入りも削除） */
    public function destroy(int $id): JsonResponse
    {
        if ($err = $this->requireAdmin()) return $err;

        $restaurant = Restaurant::find($id);
        if (!$restaurant) {
            return response()->json(['error' => 'Restaurant not found'], 404);
        }

        $deleted = $restaurant->delete();
        return response()->json(['deleted' => $deleted ? $id : null]);
    }

    private function handleUpload(Request $request): ?string
    {
        if (!$request->hasFile('image') || !$request->file('image')->isValid()) {
            return null;
        }

        return ImageOptimizer::saveOptimized(
            $request->file('image'),
            $this->uploadDir,
            $this->uploadPath,
            'restaurant',
            1200,
            false,
            82
        );
    }
}
