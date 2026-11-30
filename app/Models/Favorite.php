<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * お気に入り店舗の中間モデル（favorites テーブル）。
 * (member_id, restaurant_id) に複合 UNIQUE 制約を持ち、1会員あたり1店舗1件まで登録可能。
 * ※UI仕様上、お気に入りの総件数は表示せず「自分が登録済かどうか」のみトグル表示する。
 */
class Favorite extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'member_id',     // 登録した会員ID（members.id）
        'restaurant_id', // 対象店舗ID（restaurants.id）
        'created_at',
    ];

    /** お気に入り登録した会員 */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    /** お気に入り対象のレストラン */
    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class, 'restaurant_id');
    }
}
