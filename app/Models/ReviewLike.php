<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * レビュー「👍 役に立った」いいねの中間モデル（review_likes テーブル）。
 * (member_id, review_id) の複合 UNIQUE 制約により二重投票を防止し、
 * 詳細画面での件数表示および「役に立った順」ソートに利用される。
 */
class ReviewLike extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'member_id', // 押した会員ID（members.id）
        'review_id', // 対象レビューID（reviews.id）
        'created_at',
    ];

    /** いいねを押した会員 */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    /** 対象のレビュー */
    public function review(): BelongsTo
    {
        return $this->belongsTo(Review::class, 'review_id');
    }
}
