<?php

namespace App\Http\Controllers;

use App\Models\Member;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

/**
 * パスワード再設定コントローラ（SCR-09 メール送信画面 / SCR-10 再設定画面）。
 *
 * 【処理フロー】
 * 1. 登録メールアドレス宛に 64 文字ランダムトークン付き URL を SMTP（Gmail 等）で送信。
 * 2. DB（password_reset_tokens）には平文トークンを残さず bcrypt ハッシュのみ保存。
 * 3. 再設定時は「発行から 60 分以内」「Hash::check 一致」「有効会員」を検証し、
 *    パスワード更新後ただちに使用済みトークンを削除（再利用を防止）。
 */
class PasswordResetController extends Controller
{
    /** SCR-09: パスワード再設定メール送信フォーム表示 */
    public function showForgotForm(): View
    {
        return view('auth.forgot-password');
    }

    /** 再設定トークン発行＆SMTPメール送信処理 */
    public function sendResetLink(Request $request): RedirectResponse
    {
        $request->validate([
            'email' => 'required|email',
        ], [
            'email.required' => 'メールアドレスを入力してください。',
            'email.email'    => '正しいメールアドレス形式で入力してください。',
        ]);

        $email = trim($request->input('email'));

        // 有効な会員（delete_flg = false）のみ対象とする
        $member = Member::where('email', $email)
            ->where('delete_flg', false)
            ->first();

        if (!$member) {
            return back()
                ->withInput($request->only('email'))
                ->withErrors(['email' => 'このメールアドレスは登録されていません。']);
        }

        // 平文トークンはメール URL にのみ含め、DB にはハッシュ化した値を保存
        $plainToken = Str::random(64);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $member->email],
            [
                'token'      => Hash::make($plainToken),
                'created_at' => Carbon::now(),
            ]
        );

        // アクセス元スキーム＋ホスト（ローカル / AWS 本番どちらも自動追従）で URL 生成
        $resetUrl = $request->getSchemeAndHttpHost()
            . '/foodlog/reset-password/' . $plainToken
            . '?email=' . urlencode($member->email);

        try {
            Mail::send('emails.password-reset', [
                'member'   => $member,
                'resetUrl' => $resetUrl,
            ], function ($message) use ($member) {
                $message->to($member->email, $member->name)
                        ->subject('【FoodLog】パスワード再設定のご案内');
            });
        } catch (Throwable $e) {
            return back()
                ->withInput($request->only('email'))
                ->withErrors(['email' => 'メールの送信に失敗しました。.env の Gmail SMTP 設定を確認してください。（' . $e->getMessage() . '）']);
        }

        return back()->with('status', 'パスワード再設定用のメールを送信しました。メール内のリンクから60分以内に再設定を行ってください。');
    }

    /** SCR-10: メール内リンクから開く新パスワード入力画面 */
    public function showResetForm(Request $request, string $token): View
    {
        return view('auth.reset-password', [
            'token' => $token,
            'email' => $request->query('email', ''),
        ]);
    }

    /** トークン検証（60分期限＆ハッシュ照合）と新パスワード更新処理 */
    public function resetPassword(Request $request): RedirectResponse
    {
        $request->validate([
            'token'    => 'required|string',
            'email'    => 'required|email',
            'password' => 'required|string|min:8|confirmed',
        ], [
            'email.required'     => 'メールアドレスを入力してください。',
            'email.email'        => '正しいメールアドレス形式で入力してください。',
            'password.required'  => '新しいパスワードを入力してください。',
            'password.min'       => '新しいパスワードは8文字以上で入力してください。',
            'password.confirmed' => '新しいパスワード（確認）が一致しません。',
        ]);

        $email = trim($request->input('email'));
        $token = $request->input('token');

        $record = DB::table('password_reset_tokens')->where('email', $email)->first();

        // レコード存在 / 60分有効期限 / bcrypt照合 の 3 条件をすべて満たす必要あり
        if (
            !$record ||
            !Carbon::parse($record->created_at)->addMinutes(60)->isFuture() ||
            !Hash::check($token, $record->token)
        ) {
            return back()
                ->withInput($request->only('email'))
                ->withErrors(['email' => '再設定リンクが無効か、有効期限（60分）が切れています。もう一度メール送信からやり直してください。']);
        }

        $member = Member::where('email', $email)
            ->where('delete_flg', false)
            ->first();

        if (!$member) {
            return back()
                ->withInput($request->only('email'))
                ->withErrors(['email' => '対象の会員が見つかりません。']);
        }

        // Member モデルの hashed キャストにより自動ハッシュ化されて保存
        $member->update([
            'password' => $request->input('password'),
        ]);

        // 使用済みトークンを即座に破棄し、リプレイ攻撃を防止
        DB::table('password_reset_tokens')->where('email', $email)->delete();

        return redirect('/foodlog/login')
            ->with('status', 'パスワードを再設定しました。新しいパスワードでログインしてください。');
    }
}
