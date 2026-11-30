# FoodLog コードレビューガイド（システム構造・閲覧順まとめ）

このドキュメントは、FoodLog（Laravel 10 + Vanilla JS + MySQL）のソースコードを効率よくレビューするための **システム全体構造・データ/権限設計・おすすめの読む順番** をまとめたガイドです。

---

## 1. システム全体構造（アーキテクチャ）

FoodLog は **Laravel MVC（SSR＋軽量 JSON API）** のハイブリッド構成を採用しています。

```mermaid
flowchart LR
    Browser["ブラウザ<br/>(Blade HTML + Vanilla JS)"]

    subgraph Laravel["Laravel 10 (routes/web.php)"]
        MW["Middleware<br/>StartSession → SetLocale → VerifyCsrfToken"]
        SSR["SSR 画面系コントローラ<br/>Auth / PasswordReset / Member / Favorite / Admin*"]
        Page["CSR 枠コントローラ<br/>PageController (home / restaurant / stats)"]
        API["JSON API コントローラ<br/>Restaurant / Review / Favorite / ReviewLike / Stats"]
        Svc["Service<br/>ImageOptimizer (GD リサイズ・圧縮)"]
    end

    DB[("MySQL (foodlog)<br/>members / restaurants / reviews<br/>favorites / review_likes / password_reset_tokens")]
    FS[("public/assets/images/<br/>店舗・レビュー・アバター画像")]
    SMTP["Gmail SMTP<br/>(パスワード再設定メール)"]

    Browser --> MW
    MW --> SSR
    MW --> Page
    MW --> API
    SSR --> DB
    API --> DB
    SSR --> Svc
    API --> Svc
    Svc --> FS
    SSR --> SMTP
```

### 設計上の4つの重要ポイント
1. **すべての JSON API も `web` ミドルウェア経由**
   - `/foodlog/api/*` を `routes/web.php` に配置することで、Laravel の Session 認証（`Auth::user()`）と CSRF 保護（`X-CSRF-TOKEN`）をすべての更新系 API に自動適用しています。
2. **フロントエンドはビルド不要の Vanilla JS＋完全 XSS 対策**
   - 全 JS（`app.js` / `restaurant.js` / `stats.js` / `pagination.js`）で `createElement` + `textContent` のみを使用し、HTML 文字列の直接挿入を完全に排除しています。
3. **N+1 HTTP 通信の解消（31通信 → 1通信）**
   - トップ画面は `RestaurantController::index` がレビュー検索用テキストを 1 クエリで集約して返却、統計画面は `StatsController::index` が SQL 集計で 1 回返却します。
4. **単一画面による JP / EN 多言語対応（i18n）**
   - 画面を複製せず、`SetLocale` ミドルウェア + `lang/en.json` + Blade `__('...')` + `window.t()` で全画面・全 JS を日本語／英語へ即時切替できます。

---

## 2. テーブル構成（ER 図）

```mermaid
erDiagram
    members ||--o{ reviews : "member_id -> id"
    members ||--o{ favorites : "member_id -> id"
    members ||--o{ review_likes : "member_id -> id"
    restaurants ||--o{ reviews : "restaurant_id -> id"
    restaurants ||--o{ favorites : "restaurant_id -> id"
    reviews ||--o{ review_likes : "review_id -> id"

    members {
        bigint id PK "外部キーの参照先"
        varchar member_code UK "ログイン用会員コード (admin01, M000001)"
        varchar name
        varchar name_kana
        varchar nickname "画面表示名（変更時は全過去レビューへ自動反映）"
        varchar avatar "アイコン画像パス (NULL時は頭文字丸アイコン)"
        varchar email UK
        varchar password "bcrypt ハッシュ"
        tinyint member_type "1:管理者 / 2:一般会員"
        tinyint delete_flg "0:有効 / 1:停止"
    }
    restaurants {
        bigint id PK
        varchar name
        varchar category "VARCHAR(30)"
        varchar area "渋谷・新宿・銀座等"
        varchar price_range "予算帯"
        text description
        varchar address
        varchar image
    }
    reviews {
        bigint id PK
        bigint restaurant_id FK
        bigint member_id FK "NULL可 (ON DELETE SET NULL)"
        date date
        text order_details
        text impression
        tinyint rating "1-5"
        varchar image
    }
```

> **混同防止ポイント**: `members.id`（主キー連番）が `reviews.member_id` 等の外部キー参照先、ログイン用コードは `members.member_code` に明確分離しています。

---

## 3. コードレビューのおすすめ閲覧順（全6ステップ）

上から順に読むと、**「入口（ルーティング）→ データ構造 → 認証・認可 → 画面＆API → 共通処理 → 管理機能」** の流れで迷わず全体像を把握できます。

### STEP 1：アプリの入口と共通基盤を掴む（約5分）
1. `routes/web.php` — 全画面・全 API の URL 一覧、レート制限（`throttle`）、`auth` ミドルウェア境界を確認
2. `app/Http/Kernel.php` / `app/Http/Middleware/SetLocale.php` — リクエストごとの言語切替（`ja` / `en`）の仕組み
3. `resources/views/layouts/app.blade.php` — 共通レイアウト、ライト/ダークテーマ即時適用、`window.t()`（i18n）、`window.showToast()`（通知）
4. `resources/views/partials/header.blade.php` & `partials/footer.blade.php` — ナビ・アバター表示・言語/テーマ切替・ハンバーガーメニュー

### STEP 2：データベースとモデル設計を見る（約5分）
5. `app/Models/Member.php` — 権限区分（`TYPE_ADMIN=1` / `TYPE_GENERAL=2`）、`hashed` キャスト、アバター頭文字/色生成
6. `app/Models/Restaurant.php` / `Review.php` / `Favorite.php` / `ReviewLike.php` — リレーション・正規化構造
7. `database/migrations/`（特に `2026_11_22_000003`〜`000005`）および `database/seeders/LocalSyncSeeder.php` — スキーマ履歴と本番同期の仕組み

### STEP 3：認証・会員管理・セキュリティを見る（約10分）
8. `app/Http/Controllers/AuthController.php` — ログイン（`member_code` / `email` 両対応・`delete_flg` チェック・セッション再生成）、新規登録（自動採番 `M000001`）
9. `app/Http/Controllers/PasswordResetController.php` — 64文字トークン発行、bcrypt 保存、60分期限検証、SMTP 送信、使用後破棄
10. `app/Http/Controllers/MemberController.php` — 会員確認・プロフィール/アバター編集（`email` 自分除外 UNIQUE）・PW変更・公開レビュー履歴（PII 除外）

### STEP 4：メイン機能（店舗・レビュー・お気に入り・統計）を見る（約15分）
11. `app/Http/Controllers/RestaurantController.php` — 管理者認可（401/403）、トップ画面 1 リクエスト集約（`review_search_text`）、エリア/予算帯 CRUD
12. `app/Http/Controllers/ReviewController.php` — 二重認可ルール（投稿=ログイン必須、編集=本人のみ、削除=本人or管理者）
13. `app/Http/Controllers/FavoriteController.php` & `ReviewLikeController.php` — トグル API ＆ お気に入り一覧画面
14. `app/Http/Controllers/StatsController.php` — SQL 集計による統計ダッシュボード 1 リクエスト最適化
15. `app/Services/ImageOptimizer.php` — GD による自動リサイズ（1200px / アバター 320px 正方形）・EXIF 回転補正・安全フォールバック

### STEP 5：フロントエンド JS の描画・操作を見る（約15分）
16. `public/assets/js/pagination.js` — 全画面共通のページング UI（1頁固定＋窓表示＋数字限定ジャンプ）
17. `public/assets/js/app.js` — TOP 画面の単一 API 読込、多軸フィルタ（検索・カテゴリ・エリア・予算帯・評価・お気に入り・並び替え）
18. `public/assets/js/restaurant.js` — 詳細画面（1店舗取得・Google マップ連携・URLコピー・レビュー絞込/ソート・写真ライトボックス・モーダル CRUD）
19. `public/assets/js/stats.js` — 統計 API からのチャート＆TOP5 描画

### STEP 6：管理者機能・多言語・エラー画面を見る（約5分）
20. `app/Http/Controllers/AdminMemberController.php` — 会員一覧＆有効/停止トグル（自己停止防止ガード）
21. `app/Http/Controllers/AdminReviewController.php` — 全店舗横断レビュー監視・検索・削除
22. `app/Http/Controllers/AdminExportController.php` — UTF-8 BOM 付ストリーミング CSV 出力（店舗・レビュー）
23. `lang/en.json` — JP→EN 翻訳辞書（249キー）
24. `resources/views/errors/404.blade.php` / `403.blade.php` / `500.blade.php` — DB 非依存のカスタムエラー画面

---

## 4. レビュー時のチェック観点（セキュリティ・品質）

- **認可の二重チェック**：フロントのボタン非表示だけでなく、サーバー側コントローラでも `Auth::check()` / `isAdmin()` / `$review->member_id === Auth::id()` を検証しているか
- **CSRF / XSS / SQLi**：全更新系 JS が `X-CSRF-TOKEN` を送信しているか、DOM 描画で `textContent` のみ使っているか、クエリがすべて Eloquent/バインドパラメータ経由か
- **プライバシー境界**：公開ページ（`/users/{id}`・`/api/reviews.php`）に `email` / `name` / `member_code` / `password` が一切含まれていないか
- **DB 整合性**：`members.id` と `members.member_code` の使い分け、削除時の `ON DELETE CASCADE` / `SET NULL` の挙動
