<?php

namespace App\Http\Controllers;

use App\Models\Member;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * 管理者専用：会員管理コントローラ（SCR-13 /foodlog/admin/members）。
 * 全登録会員のステータス確認およびアカウント有効／停止（delete_flg）切替を行う。
 * ※自分自身のアカウントを誤って停止できないようガード処理を入れている。
 */
class AdminMemberController extends Controller
{
    /** 管理者認可ガード（未ログインまたは一般会員なら 403 画面へ遷移） */
    private function ensureAdmin(): void
    {
        if (!Auth::check() || !Auth::user()->isAdmin()) {
            abort(403, '管理者権限が必要です。');
        }
    }

    /** SCR-13: 会員一覧とサマリー件数（総数・有効・停止中）を表示 */
    public function index(): View
    {
        $this->ensureAdmin();

        // 管理者→一般会員の順、同種別内は ID 昇順で取得し各会員の投稿件数も集計
        $members = Member::withCount('reviews')
            ->orderBy('member_type', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        return view('admin.members', [
            'members'       => $members,
            'totalCount'    => $members->count(),
            'activeCount'   => $members->where('delete_flg', false)->count(),
            'disabledCount' => $members->where('delete_flg', true)->count(),
        ]);
    }

    /** 指定会員の delete_flg（0:有効 / 1:停止）を反転して保存 */
    public function toggleStatus(int $id): RedirectResponse
    {
        $this->ensureAdmin();

        $target = Member::findOrFail($id);

        if ($target->id === Auth::id()) {
            return back()->withErrors([
                'status' => '自分自身のアカウントは停止できません。',
            ]);
        }

        $target->delete_flg = !$target->delete_flg;
        $target->save();

        $label = $target->delete_flg ? '停止' : '有効化';

        return back()->with('status', "会員「{$target->nickname}（{$target->member_code}）」を{$label}しました。");
    }
}
