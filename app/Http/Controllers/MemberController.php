<?php

namespace App\Http\Controllers;

use App\Models\Member;
use App\Models\Review;
use App\Services\ImageOptimizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * 会員プロフィール＆公開レビュー履歴コントローラ。
 * - SCR-06  (/member)          : ログイン中会員の情報確認（要認証）
 * - SCR-06b (/member/edit)     : プロフィール・アバター画像編集（要認証）
 * - SCR-07  (/member/password) : パスワード変更（要認証）
 * - SCR-12  (/users/{id})      : 公開ユーザーレビュー履歴（未ログインでも閲覧可・PII非表示）
 */
class MemberController extends Controller
{
    /** SCR-06: 会員情報確認画面 */
    public function show(): View
    {
        return view('member.show', [
            'member' => Auth::user(),
        ]);
    }

    /** SCR-06b: 会員情報・アバター編集画面 */
    public function editProfile(): View
    {
        return view('member.edit', [
            'member' => Auth::user(),
        ]);
    }

    /**
     * SCR-06b: 会員情報・アバター更新処理。
     * - メールアドレスは自分自身（ignore($member->id)）を除いて UNIQUE チェック。
     * - ニックネーム変更時は reviews.member_id による結合表示のため過去レビューにも即時反映。
     * - アバター画像は ImageOptimizer で 320×320 の正方形に自動トリミング＆圧縮保存。
     */
    public function updateProfile(Request $request): RedirectResponse
    {
        /** @var Member $member */
        $member = Auth::user();

        $validated = $request->validate([
            'name'          => ['required', 'string', 'max:100'],
            'name_kana'     => ['required', 'string', 'max:100'],
            'nickname'      => ['required', 'string', 'max:50'],
            'email'         => ['required', 'email', 'max:255', Rule::unique('members', 'email')->ignore($member->id)],
            'avatar'        => ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,webp', 'max:5120'],
            'remove_avatar' => ['nullable', 'boolean'],
        ], [
            'name.required'      => 'お名前を入力してください。',
            'name_kana.required' => 'お名前（カナ）を入力してください。',
            'nickname.required'  => 'ニックネームを入力してください。',
            'email.required'     => 'メールアドレスを入力してください。',
            'email.email'        => '正しいメールアドレス形式で入力してください。',
            'email.unique'       => 'このメールアドレスはすでに使用されています。',
            'avatar.image'       => 'アイコンには画像ファイルを選択してください。',
            'avatar.max'         => 'アイコン画像は5MB以内でアップロードしてください。',
        ]);

        $updateData = [
            'name'      => trim($validated['name']),
            'name_kana' => trim($validated['name_kana']),
            'nickname'  => trim($validated['nickname']),
            'email'     => trim($validated['email']),
        ];

        if ($request->boolean('remove_avatar')) {
            $updateData['avatar'] = null;
        } elseif ($request->hasFile('avatar') && $request->file('avatar')->isValid()) {
            $avatarDir = public_path('assets/images/avatars/');
            $updateData['avatar'] = ImageOptimizer::saveOptimized(
                $request->file('avatar'),
                $avatarDir,
                'assets/images/avatars',
                'avatar_' . $member->id,
                320,
                true,
                84
            );
        }

        $member->update($updateData);

        return redirect('/foodlog/member')->with('status', __('会員情報を更新しました。'));
    }

    /** SCR-07: パスワード変更画面 */
    public function editPassword(): View
    {
        return view('member.password', [
            'member' => Auth::user(),
        ]);
    }

    /** SCR-07: 現在のパスワード照合後に新パスワードへ更新 */
    public function updatePassword(Request $request): RedirectResponse
    {
        $request->validate([
            'current_password' => 'required|string',
            'password'         => 'required|string|min:8|confirmed',
        ], [
            'current_password.required' => '現在のパスワードを入力してください。',
            'password.required'         => '新しいパスワードを入力してください。',
            'password.min'              => '新しいパスワードは8文字以上で入力してください。',
            'password.confirmed'        => '新しいパスワード（確認）が一致しません。',
        ]);

        $member = Auth::user();

        if (!Hash::check($request->input('current_password'), $member->password)) {
            return back()->withErrors([
                'current_password' => '現在のパスワードが正しくありません。',
            ]);
        }

        $member->update([
            'password' => $request->input('password'),
        ]);

        return back()->with('status', 'パスワードを変更しました。');
    }

    /**
     * SCR-12: ユーザー別公開レビュー履歴画面（/foodlog/users/{id}）。
     * 【プライバシー保護】氏名・カナ・メールアドレス・member_code 等の個人情報は一切渡さず、
     * ニックネーム・アバター・投稿統計・レビュー一覧のみをビューへ渡す。
     */
    public function publicProfile(int $id): View
    {
        $target = Member::where('id', $id)
            ->where('delete_flg', false)
            ->firstOrFail();

        $reviews = Review::with('restaurant')
            ->where('member_id', $target->id)
            ->orderBy('date', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        $rated = $reviews->filter(fn ($rv) => (int) ($rv->rating ?? 0) > 0);
        $avgRating = $rated->count() > 0
            ? round($rated->avg('rating'), 1)
            : null;
        $restaurantCount = $reviews->pluck('restaurant_id')->unique()->count();

        $reviewsPayload = $reviews->map(function ($rv) {
            return [
                'id'              => $rv->id,
                'restaurant_id'   => $rv->restaurant_id,
                'restaurant_name' => $rv->restaurant?->name ?? 'Unknown Restaurant',
                'date'            => $rv->date,
                'order_details'   => $rv->order_details,
                'impression'      => $rv->impression,
                'rating'          => $rv->rating,
                'image'           => $rv->image,
            ];
        })->values();

        return view('member.reviews', [
            'nickname'        => $target->nickname,
            'avatar'          => $target->avatar,
            'avatarInitial'   => $target->avatarInitial(),
            'avatarColor'     => $target->avatarColor(),
            'isAdmin'         => $target->isAdmin(),
            'totalReviews'    => $reviews->count(),
            'restaurantCount' => $restaurantCount,
            'avgRating'       => $avgRating,
            'reviewsPayload'  => $reviewsPayload,
        ]);
    }
}
