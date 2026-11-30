<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * レストラン（店舗）モデル（restaurants テーブル）。
 *
 * - created_at のみ保持し updated_at カラムを持たないため $timestamps = false。
 * - 店舗削除時は外部キー ON DELETE CASCADE により配下の reviews / favorites も連動削除される。
 */
class Restaurant extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [
        'name',        // 店名（最大50文字バリデーション）
        'category',    // カテゴリ（VARCHAR(30): Japanese, Italian 等）
        'area',        // エリア（例: 渋谷, 新宿, 銀座）
        'price_range', // 予算帯（〜¥1,000 / ¥1,000〜¥3,000 / ¥3,000〜）
        'description', // 紹介文
        'address',     // 住所（詳細画面から Google マップ検索へ連携）
        'image',       // 画像の公開相対パス（例: assets/images/real_rest_01.jpg）
        'emoji',       // 画像未設定時のフォールバック絵文字
        'created_at',
    ];

    /** この店舗に投稿されたレビュー一覧（1対多） */
    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    /** この店舗をお気に入り登録しているレコード一覧（1対多） */
    public function favorites(): HasMany
    {
        return $this->hasMany(Favorite::class, 'restaurant_id');
    }
}
