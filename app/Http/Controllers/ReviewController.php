<?php

namespace App\Http\Controllers;

use App\Models\Review;
use App\Models\ReviewLike;
use App\Services\ImageOptimizer;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

/**
 * レビュー CRUD API コントローラ（/foodlog/api/reviews.php）。
 *
 * 【権限ルール（フロント表示制御＋API 側での二重検証）】
 * - GET    : 全員閲覧可（投稿者ニックネーム・アバター・役に立った件数＆押下済みフラグ付与）
 * - POST   : ログイン必須（member_id は必ず Auth::id() を使用し、リクエスト改ざんを防止）
 * - UPDATE : 投稿者本人のみ（管理者であっても他人のレビュー内容は改変不可）
 * - DELETE : 投稿者本人 または 管理者（不適切投稿のモデレーション削除を許可）
 */
class ReviewController extends Controller
{
    private string $uploadDir;
    private string $uploadPath = 'assets/images/';

    public function __construct()
    {
        $this->uploadDir = public_path('assets/images/');
    }

    /** 指定店舗（restaurant_id）の全レビューを新しい順で返却 */
    public function index(Request $request): JsonResponse
    {
        $restaurantId = $request->query('restaurant_id');
        if (!$restaurantId) {
            return response()->json(['error' => 'restaurant_id required'], 400);
        }

        $userLikedIds = Auth::check()
            ? ReviewLike::where('member_id', Auth::id())->pluck('review_id')->flip()->all()
            : [];

        $reviews = Review::with('member:id,nickname,avatar')
            ->withCount('likes')
            ->where('restaurant_id', $restaurantId)
            ->orderBy('date', 'DESC')
            ->orderBy('created_at', 'DESC')
            ->get()
            ->map(function ($rv) use ($userLikedIds) {
                $data = $rv->toArray();
                $data['member_nickname'] = $rv->member?->nickname;
                $data['member_avatar']   = $rv->member?->avatar;
                $data['likes_count']     = $rv->likes_count;
                $data['is_liked']        = isset($userLikedIds[$rv->id]);
                unset($data['member']);
                return $data;
            });

        return response()->json($reviews);
    }

    /** レビュー新規投稿（要ログイン・未来日禁止・画像最大1200px自動圧縮） */
    public function store(Request $request): JsonResponse
    {
        if (!Auth::check()) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'restaurant_id' => 'required|integer|exists:restaurants,id',
            'date'          => 'required|date|before_or_equal:today',
            'order_details' => 'required|string|max:200',
            'impression'    => 'required|string|max:500',
            'rating'        => 'required|integer|min:1|max:5',
            'image'         => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:10240',
        ]);

        $imagePath = $this->handleUpload($request);

        $review = Review::create([
            'restaurant_id' => $validated['restaurant_id'],
            'member_id'     => Auth::id(),
            'date'          => $validated['date'],
            'order_details' => $validated['order_details'],
            'impression'    => $validated['impression'],
            'rating'        => $validated['rating'],
            'image'         => $imagePath,
        ]);

        $review->load('member:id,nickname,avatar');
        $data = $review->toArray();
        $data['member_nickname'] = $review->member?->nickname;
        $data['member_avatar']   = $review->member?->avatar;
        unset($data['member']);

        return response()->json($data);
    }

    /** レビュー編集（投稿者本人のみ許可・画像未選択なら既存画像を維持） */
    public function update(Request $request, int $id): JsonResponse
    {
        if (!Auth::check()) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $review = Review::find($id);
        if (!$review) {
            return response()->json(['error' => 'Review not found'], 404);
        }

        // 投稿者本人のみ編集可（管理者でも他人のレビューは編集不可）
        if ((int) $review->member_id !== (int) Auth::id()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $validated = $request->validate([
            'date'          => 'required|date|before_or_equal:today',
            'order_details' => 'required|string|max:200',
            'impression'    => 'required|string|max:500',
            'rating'        => 'required|integer|min:1|max:5',
            'image'         => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:10240',
        ]);

        $updateData = [
            'date'          => $validated['date'],
            'order_details' => $validated['order_details'],
            'impression'    => $validated['impression'],
            'rating'        => $validated['rating'],
        ];

        if ($request->hasFile('image') && $request->file('image')->isValid()) {
            $imagePath = $this->handleUpload($request);
            if ($imagePath) {
                $updateData['image'] = $imagePath;
            }
        }

        $review->update($updateData);

        return response()->json($review);
    }

    /** レビュー削除（投稿者本人または管理者のみ許可） */
    public function destroy(int $id): JsonResponse
    {
        if (!Auth::check()) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $review = Review::find($id);
        if (!$review) {
            return response()->json(['error' => 'Review not found'], 404);
        }

        // 投稿者本人 または 管理者のみ削除可
        if (!Auth::user()->isAdmin() && (int) $review->member_id !== (int) Auth::id()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $deleted = $review->delete();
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
            'review',
            1200,
            false,
            82
        );
    }
}
