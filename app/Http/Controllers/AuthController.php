<?php

namespace App\Http\Controllers;

use App\Models\Member;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

/**
 * 認証・新規会員登録コントローラ（SCR-05 ログイン / SCR-08 ログアウト / SCR-11 新規登録）。
 *
 * 【セキュリティ方針】
 * - ログイン・登録 POST には routes/web.php 側で throttle:10,1 を付与。
 * - ログイン/登録成功時は session()->regenerate() でセッション固定攻撃を防止。
 * - ログアウト時は invalidate() + regenerateToken() でセッション＆CSRFトークンを破棄。
 * - delete_flg = true（管理者により停止済）の会員はログイン不可。
 */
class AuthController extends Controller
{
    /** SCR-05: ログイン画面を表示（ログイン済みならホームへ戻す） */
    public function showLogin(): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect('/foodlog/');
        }
        return view('auth.login');
    }

    /**
     * ログイン認証処理。
     * member_code（会員コード）または email のどちらでもログイン可能。
     */
    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'login_id' => 'required|string',
            'password' => 'required|string',
        ], [
            'login_id.required' => '会員IDまたはメールアドレスを入力してください。',
            'password.required' => 'パスワードを入力してください。',
        ]);

        $loginId = trim($credentials['login_id']);

        // 有効会員（delete_flg = false）から会員コードまたはメール一致を検索
        $member = Member::where('delete_flg', false)
            ->where(function ($query) use ($loginId) {
                $query->where('member_code', $loginId)
                      ->orWhere('email', $loginId);
            })
            ->first();

        // 存在有無を攻撃者に推測させないよう、未存在・パスワード不一致とも同一のエラー文言を返す
        if (!$member || !Hash::check($credentials['password'], $member->password)) {
            return back()
                ->withInput($request->only('login_id'))
                ->withErrors(['login_id' => '会員ID・メールアドレス、またはパスワードが正しくありません。']);
        }

        Auth::login($member);
        $request->session()->regenerate();

        return redirect()->intended('/foodlog/');
    }

    /** ログアウト処理（セッション破棄 → 完了画面 SCR-08 へ遷移） */
    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/foodlog/logout');
    }

    /** SCR-08: ログアウト完了画面 */
    public function showLogout(): View
    {
        return view('auth.logout');
    }

    /** SCR-11: 新規会員登録画面（ログイン済みならホームへ戻す） */
    public function showRegister(): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect('/foodlog/');
        }
        return view('auth.register');
    }

    /**
     * 新規会員登録処理（メール認証なし・一般会員 TYPE_GENERAL として即時登録＆自動ログイン）。
     * member_code はシステム側で M + 6桁ゼロ埋め連番（例: M000014）を自動採番する。
     */
    public function register(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name'      => ['required', 'string', 'max:100'],
            'name_kana' => ['required', 'string', 'max:100'],
            'nickname'  => ['required', 'string', 'max:50'],
            'email'     => ['required', 'email', 'max:255', 'unique:members,email'],
            'password'  => ['required', 'string', 'min:8', 'max:100', 'confirmed'],
        ], [
            'name.required'      => 'お名前を入力してください。',
            'name_kana.required' => 'お名前（カナ）を入力してください。',
            'nickname.required'  => 'ニックネームを入力してください。',
            'email.required'     => 'メールアドレスを入力してください。',
            'email.email'        => '正しいメールアドレス形式で入力してください。',
            'email.unique'       => 'このメールアドレスはすでに登録されています。',
            'password.required'  => 'パスワードを入力してください。',
            'password.min'       => 'パスワードは8文字以上で入力してください。',
            'password.confirmed' => 'パスワード（確認）が一致しません。',
        ]);

        // システム側で一意の会員コードを自動採番（例: M000014）
        $seq = (int) (Member::max('id') ?? 0) + 1;
        do {
            $memberCode = 'M' . str_pad((string) $seq, 6, '0', STR_PAD_LEFT);
            $seq++;
        } while (Member::where('member_code', $memberCode)->exists());

        $member = Member::create([
            'member_code' => $memberCode,
            'name'        => trim($validated['name']),
            'name_kana'   => trim($validated['name_kana']),
            'nickname'    => trim($validated['nickname']),
            'email'       => trim($validated['email']),
            'password'    => $validated['password'],
            'member_type' => Member::TYPE_GENERAL,
            'delete_flg'  => false,
        ]);

        Auth::login($member);
        $request->session()->regenerate();

        return redirect('/foodlog/member')
            ->with('status', "会員登録が完了しました！あなたの会員IDは「{$member->member_code}」です。");
    }
}
