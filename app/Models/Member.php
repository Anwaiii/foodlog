<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * 会員モデル（members テーブル / Laravel 認証ガードのユーザー主体）。
 *
 * 【カラム設計のポイント】
 * - id          : 主キー（BIGINT UNSIGNED）。reviews / favorites / review_likes の member_id 外部キーの参照先。
 * - member_code : ログイン用・表示用の会員コード（例: admin01, M000001）。外部キー member_id との混同を避けるため改名済み。
 * - member_type : 権限区分（1 = 管理者 / 2 = 一般会員）。
 * - delete_flg  : 論理削除・停止フラグ（true の場合はログイン不可・公開履歴も非表示）。
 */
class Member extends Authenticatable
{
    use HasFactory;

    /** 管理者権限（店舗CRUD・全レビュー削除・会員管理・CSV出力が可能） */
    public const TYPE_ADMIN = 1;

    /** 一般会員権限（自分のレビュー投稿/編集/削除・お気に入り・役に立ったが可能） */
    public const TYPE_GENERAL = 2;

    protected $table = 'members';

    protected $fillable = [
        'member_code',
        'name',
        'name_kana',
        'password',
        'nickname',
        'avatar',
        'email',
        'member_type',
        'delete_flg',
    ];

    // JSON シリアライズ時にパスワードハッシュが絶対に漏れないよう隠蔽
    protected $hidden = [
        'password',
    ];

    protected $casts = [
        'member_type' => 'integer',
        'delete_flg'  => 'boolean',
        // Laravel 10 の hashed キャストにより代入時に自動 bcrypt ハッシュ化される
        'password'    => 'hashed',
    ];

    /** 管理者かどうかを判定する */
    public function isAdmin(): bool
    {
        return $this->member_type === self::TYPE_ADMIN;
    }

    /** この会員が投稿したレビュー一覧（reviews.member_id -> members.id） */
    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class, 'member_id');
    }

    /** アバター画像未設定時に表示する頭文字（ニックネーム先頭1文字） */
    public function avatarInitial(): string
    {
        $name = trim((string) ($this->nickname ?: $this->name ?: 'U'));
        return mb_strtoupper(mb_substr($name, 0, 1));
    }

    /** 会員IDに基づいて一貫したアバター背景色を返す */
    public function avatarColor(): string
    {
        $palette = ['#ff6b35', '#7c3aed', '#06b6d4', '#22c55e', '#f59e0b', '#ec4899', '#3b82f6'];
        return $palette[((int) $this->id) % count($palette)];
    }
}
