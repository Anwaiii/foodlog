<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * レビュー投稿モデル（reviews テーブル）。
 *
 * - 投稿者ニックネームはここへ重複保存せず、member_id（members.id への外部キー）で正規化。
 *   そのため会員がニックネームやアバターを変更すると全過去レビューへ自動で最新情報が反映される。
 */
class Review extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [
        'restaurant_id', // 対象店舗ID（restaurants.id）
        'member_id',     // 投稿者ID（members.id。編集・削除権限の判定にも使用）
        'date',          // 訪問・注文日（未来日はバリデーションで禁止）
        'order_details', // 注文したメニュー（最大200文字）
        'impression',    // 感想・レビュー本文（最大500文字）
        'rating',        // 星評価（1〜5）
        'image',         // 投稿写真の公開相対パス（任意・1枚）
        'created_at',
    ];

    /** 紐づくレストラン（多対1） */
    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class);
    }

    /** 投稿者会員（多対1：reviews.member_id -> members.id） */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    /** このレビューに押された「役に立った」一覧（1対多） */
    public function likes(): HasMany
    {
        return $this->hasMany(ReviewLike::class, 'review_id');
    }
}
