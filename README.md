# Certify LMS

マルチ資格対応の資格学習プラットフォームです。受講生は資格ごとの教材で学習し、演習問題・模擬試験で理解度を確かめながら、コーチの面談サポートを受けて資格取得を目指せます。

> プロジェクト構造・ドメインモデル・コードの読み進め方は [ONBOARDING.md](./ONBOARDING.md) を参照してください。

## 主な機能

| ロール | 機能 |
|---|---|
| 受講生（student） | 教材閲覧 / 演習問題・苦手分野ドリル / 模擬試験（分野別ヒートマップ・合格可能性スコア）/ 面談予約 / 追加面談購入（Stripe Checkout）/ チャット / 学習時間・進捗・ストリーク管理 / 修了証の受領 |
| コーチ（coach） | 教材・演習問題・模試の管理 / 担当受講生の進捗フォロー / 面談対応・面談メモ / チャット |
| 管理者（admin） | ユーザー招待・管理 / 資格・資格分類マスタ管理 / 資格へのコーチ割当 / 面談回数の付与 / 全体ダッシュボード |

## 動作環境

- Docker Desktop / Docker Compose
- 開発環境は Laravel Sail で構築します（PHP コンテナ・MySQL・Mailpit・phpMyAdmin を起動）

## 環境構築手順

### 1. リポジトリの clone

```bash
git clone <このリポジトリの URL>
cd <リポジトリ名>
```

### 2. 環境変数ファイルの作成

```bash
cp .env.example .env
```

`.env.example` は Sail 向けに設定済みのため、コピーするだけでローカル開発を始められます（外部サービス連携のキーは後述）。

### 3. 依存パッケージのインストール（初回のみ）

`vendor/` がまだ無いため、初回のみ Docker 経由で Composer を実行します。

```bash
docker run --rm \
    -u "$(id -u):$(id -g)" \
    -v "$(pwd):/var/www/html" \
    -w /var/www/html \
    laravelsail/php84-composer:latest \
    composer install --ignore-platform-reqs
```

### 4. Sail エイリアスの設定（推奨）

```bash
alias sail='./vendor/bin/sail'
```

以降のコマンドはこのエイリアス前提で記載します（未設定の場合は `./vendor/bin/sail` に読み替えてください）。

### 5. コンテナの起動

```bash
sail up -d
```

### 6. アプリケーションの初期化

```bash
sail artisan key:generate
sail artisan storage:link
sail artisan migrate:fresh --seed
```

`storage:link` は教材画像・プロフィール画像の配信に必要です。`migrate:fresh --seed` でテーブル作成とデモデータ投入が行われます（いつでも再実行してデータを初期状態に戻せます）。

### 7. フロントエンドのビルド

```bash
sail npm install
sail npm run build
```

Blade / CSS / JS を編集しながら開発する場合は、`build` の代わりに `sail npm run dev` を起動したままにしてください（Vite のホットリロードが効きます）。

### 8. 動作確認

[http://localhost:8000](http://localhost:8000) にアクセスし、下記の[ログインアカウント](#ログインアカウント)でログインできればセットアップ完了です。

## 開発環境 URL

| 用途 | URL |
|---|---|
| アプリケーション | [http://localhost:8000](http://localhost:8000) |
| phpMyAdmin（DB 確認） | [http://localhost:8080](http://localhost:8080) |
| Mailpit（メール確認） | [http://localhost:8025](http://localhost:8025) |

アプリケーションが送信するメール（招待メールなど）はすべて Mailpit に届きます。実際のメールは送信されません。

## ログインアカウント

`migrate:fresh --seed` 後、以下の固定アカウントが使えます（パスワードはすべて `password`）。

| ロール | メールアドレス | 備考 |
|---|---|---|
| 管理者 | admin@certify-lms.test | 全機能にアクセス可能 |
| コーチ | coach@certify-lms.test | IT 系資格の担当 |
| コーチ | coach2@certify-lms.test | ビジネス系資格の担当 |
| 受講生 | student@certify-lms.test | 受講中の資格・学習履歴・面談などのデモデータ付き |

このほか、ライフサイクル（招待中 / 受講中 / 卒業 / 退会）を網羅したデモユーザーが投入されます。

> 本サービスは**招待制**です。公開の会員登録画面はありません。新規ユーザーを作るには、管理者でログイン → ユーザー管理から招待 → Mailpit で招待メールの URL を開く → オンボーディング登録、という流れになります。

## 追加面談購入（Stripe Checkout）・Webhook のローカル動作確認

追加面談購入には Stripe のテスト環境を使用します。Stripe のAPIシークレットキーと Webhook 署名シークレットが未設定の場合、実際の Checkout 決済は利用できません。既存の学習機能や自動テストの実行には Stripe の実キーは不要です。

### 1. Stripe テストキーを設定する

Stripe のテスト環境で APIシークレットキー（`sk_test_` で始まる値）を取得し、ローカルの `.env` に設定します。

```dotenv
STRIPE_SECRET_KEY=sk_test_ここにテスト用APIシークレットキー
```

APIシークレットキーは `.env` のみに設定し、Git にコミットしないでください。`.env.example` には空欄の設定項目を残します。

### 2. アプリケーションを起動する

```bash
sail up -d
```

### 3. Stripe CLI で Webhook を転送する

ローカル PC に Stripe CLI をインストールし、別のターミナルで Stripe アカウントにログインします。

```bash
stripe login
stripe listen --forward-to http://localhost:8000/webhooks/stripe
```

`stripe listen` の出力に表示される `whsec_` で始まる署名シークレットを、ローカルの `.env` に設定します。

```dotenv
STRIPE_WEBHOOK_SECRET=whsec_ここにStripe CLIが表示した値
```

環境変数の変更後は Laravel の設定キャッシュをクリアします。

```bash
sail artisan config:clear
```

`stripe listen` は Webhook を受信する間、起動したままにしてください。

### 4. テスト購入を実行する

1. `student@certify-lms.test` でログインします（受講中の受講生）。
2. `/meeting-quota/checkout` を開き、公開中の面談パックを選択します。公開中のパックがない場合は、管理者画面で面談パックを公開してください。
3. Stripe Checkout のテスト決済画面で、Stripe が案内するテストカード（例：`4242 4242 4242 4242`、将来の有効期限、任意の CVC）を使用して支払います。実際のカード番号は入力しないでください。
4. 決済完了後、`/meeting-quota/success` に戻ることを確認します。
5. `stripe listen` のターミナルで `checkout.session.completed` が転送され、Webhook が成功応答を返していることを確認します。
6. 面談回数の残数と履歴を確認し、購入した面談回数が一度だけ加算されていることを確認します。反映はブラウザの完了画面表示ではなく、署名検証済みの Webhook 受信を契機に行われます。

### 5. 失敗・重複・署名不正を確認する

- Stripe Checkout から購入画面へ戻り、キャンセルした場合に面談回数が加算されないことを確認します。
- 同じ決済完了イベントが再送されても、面談回数が重複加算されないことを確認します。
- 署名が無効な Webhook は HTTP 400 で拒否されることを確認します。

署名検証・重複受信・失敗イベントなどの自動テストは、以下で実行できます。

```bash
sail artisan test --filter=MeetingQuotaCheckoutTest
sail artisan test --filter=StripeWebhookTest
```

**注意:** `stripe trigger checkout.session.completed` はテスト用の擬似イベントを生成しますが、このアプリケーションで作成した `payments` レコードと対応しないことがあります。面談回数の加算確認には、手順4のアプリケーションからの実際のテスト購入を使用してください。

## 外部サービス連携の設定

Certify LMS では、以下の外部サービスを利用できます。

| サービス | 用途 | 必須設定 |
|---|---|---|
| Google Calendar | コーチの予定確認・面談予定の登録 | OAuth 認証情報 |
| Gemini API | AI 相談機能 | API キー |
| Stripe | 追加面談購入・決済処理 | API キー・Webhook 署名シークレット |
| Pusher | チャットのリアルタイム配信 | アプリケーション認証情報 |

外部サービスの設定は利用する機能に応じて行ってください。未設定の場合でも、外部連携を必要としない基本機能や自動テストは利用できます。

認証情報は必ず `.env` に設定し、Git にコミットしないでください。

設定変更後は、必要に応じて Laravel の設定キャッシュをクリアしてください。

```bash
sail artisan config:clear
```

## 1. Google Calendar（面談予定連携）

Google Calendar と連携すると、コーチのGoogleカレンダーに登録されている予定を面談予約時に確認し、確定した面談予定をGoogleカレンダーに登録できます。

Google Calendar との連携はコーチ単位で行います。

### 1-1. Google Cloud プロジェクトの作成

1. Google Cloud Console にアクセスします。
2. Google アカウントでログインします。
3. 新しいプロジェクトを作成します。
4. プロジェクト名を設定します（例：Certify LMS）。

### 1-2. Google Calendar API の有効化

1. 作成したプロジェクトを選択します。
2. API とサービスからライブラリを開きます。
3. Google Calendar API を検索します。
4. Google Calendar API を有効にします。

### 1-3. OAuth 同意画面の設定

1. Google Auth Platform の OAuth 同意画面を開きます。
2. アプリケーション名を設定します。
3. ユーザーサポート用メールアドレスを設定します。
4. 対象ユーザーを設定します。
5. 必要な情報を保存します。

テスト公開の場合は、テストユーザーに連携するGoogleアカウントを追加してください。

### 1-4. OAuth クライアント ID の作成

1. Google Auth Platform のクライアント設定を開きます。
2. OAuth クライアントを作成します。
3. アプリケーションの種類は「ウェブアプリケーション」を選択します。
4. 名前を設定します。
5. 承認済みのリダイレクト URI に以下を登録します。

```text
http://localhost:8000/settings/google-calendar/callback
```

6. 作成後、クライアント ID とクライアントシークレットを取得します。

### 1-5. `.env` の設定

取得した認証情報を `.env` に設定します。

```dotenv
GOOGLE_CALENDAR_CLIENT_ID=取得したクライアントID
GOOGLE_CALENDAR_CLIENT_SECRET=取得したクライアントシークレット
GOOGLE_CALENDAR_REDIRECT_URI=http://localhost:8000/settings/google-calendar/callback
```

なお、上記のリダイレクトURIはローカル開発環境用です。本番環境や異なるドメインで利用する場合は、実際のアプリケーションURLに合わせて `GOOGLE_CALENDAR_REDIRECT_URI` を変更し、Google Cloud Console側の承認済みリダイレクトURIにも同じURLを登録してください。

### 1-6. Google Calendar との連携

1. アプリケーションにコーチアカウントでログインします。
2. 設定画面から面談可用枠の設定画面を開きます。
3. Google Calendar 連携を実行します。
4. Google アカウントを選択します。
5. カレンダーへのアクセスを許可します。
6. アプリケーションに戻り、連携完了を確認します。

連携解除は同じ設定画面から行えます。

## 2. Gemini API（AI 相談機能）

Gemini API を利用して、受講生向けの AI 相談機能を提供します。

### 2-1. Google AI Studio で API キーを取得する

1. Google AI Studio にアクセスします。
2. Google アカウントでログインします。
3. API キーの管理画面を開きます。
4. API キーを作成します。
5. 発行された API キーをコピーします。

### 2-2. `.env` の設定

取得した API キーを `.env` に設定します。

```dotenv
AI_CHAT_ENABLED=true
GEMINI_API_KEY=取得したAPIキー
GEMINI_MODEL=gemini-3.5-flash-lite
GEMINI_TIMEOUT=30
AI_CHAT_DAILY_LIMIT=50
AI_CHAT_CONVERSATION_LIMIT=30
```

各設定項目の意味は以下のとおりです。

| 環境変数 | 内容 | デフォルト値 |
|---|---|---|
| AI_CHAT_ENABLED | AI 相談機能の有効・無効 | false |
| GEMINI_API_KEY | Gemini API キー | なし |
| GEMINI_MODEL | 使用する Gemini モデル | gemini-3.5-flash-lite |
| GEMINI_TIMEOUT | API 通信タイムアウト（秒） | 30 |
| AI_CHAT_DAILY_LIMIT | 1日あたりの質問回数上限 | 50 |
| AI_CHAT_CONVERSATION_LIMIT | 会話履歴の取得上限 | 30 |

### 2-3. 設定の反映

```bash
sail artisan config:clear
```

### 2-4. 動作確認

1. 受講中の受講生アカウントでログインします。
2. AI 相談機能を開きます。
3. 質問を送信します。
4. Gemini API から回答が返ってくることを確認します。

AI 相談機能は `AI_CHAT_ENABLED=true` に設定した場合のみ有効になります。

## 3. Stripe（追加面談購入・Webhook）

追加面談購入には Stripe のテスト環境を使用します。

Stripe の API シークレットキーと Webhook 署名シークレットが未設定の場合、実際の Checkout 決済は利用できません。

既存の学習機能や自動テストの実行には Stripe の実キーは不要です。

### 3-1. Stripe アカウントの作成

1. Stripe のアカウントを作成します。
2. Stripe ダッシュボードにログインします。
3. テスト環境に切り替えます。
4. 開発者向けの API キー画面を開きます。
5. テスト用 API シークレットキー（`sk_test_` で始まる値）を取得します。

### 3-2. `.env` の設定

```dotenv
STRIPE_SECRET_KEY=sk_test_ここにテスト用APIシークレットキー
```

API シークレットキーは `.env` のみに設定してください。

### 3-3. Stripe CLI のインストール

Webhook のローカル動作確認には Stripe CLI を使用します。

Stripe CLI をローカル PC にインストールし、ターミナルで以下を実行します。

```bash
stripe login
```

ブラウザで Stripe アカウントとの認証を完了させます。

### 3-4. Webhook の転送設定

別のターミナルで以下を実行します。

```bash
stripe listen --forward-to http://localhost:8000/webhooks/stripe
```

`stripe listen` の出力に表示される `whsec_` で始まる署名シークレットをコピーします。

`.env` に以下を設定します。

```dotenv
STRIPE_WEBHOOK_SECRET=whsec_ここにStripe CLIが表示した値
```

### 3-5. 設定の反映

```bash
sail artisan config:clear
```

`stripe listen` は Webhook を受信する間、起動したままにしてください。

### 3-6. テスト購入を実行する

1. `student@certify-lms.test` でログインします（受講中の受講生）。
2. `/meeting-quota/checkout` を開き、公開中の面談パックを選択します。公開中のパックがない場合は、管理者画面で面談パックを公開してください。
3. Stripe Checkout のテスト決済画面で、Stripe が案内するテストカード（例：`4242 4242 4242 4242`、将来の有効期限、任意の CVC）を使用して支払います。実際のカード番号は入力しないでください。
4. 決済完了後、`/meeting-quota/success` に戻ることを確認します。
5. `stripe listen` のターミナルで `checkout.session.completed` が転送され、Webhook が成功応答を返していることを確認します。
6. 面談回数の残数と履歴を確認し、購入した面談回数が一度だけ加算されていることを確認します。

反映はブラウザの完了画面表示ではなく、署名検証済みの Webhook 受信を契機に行われます。

### 3-7. 失敗・重複・署名不正を確認する

- Stripe Checkout から購入画面へ戻り、キャンセルした場合に面談回数が加算されないことを確認します。
- 同じ決済完了イベントが再送されても、面談回数が重複加算されないことを確認します。
- 署名が無効な Webhook は HTTP 400 で拒否されることを確認します。

署名検証・重複受信・失敗イベントなどの自動テストは、以下で実行できます。

```bash
sail artisan test --filter=MeetingQuotaCheckoutTest
sail artisan test --filter=StripeWebhookTest
```

**注意：** `stripe trigger checkout.session.completed` はテスト用の擬似イベントを生成しますが、このアプリケーションで作成した `payments` レコードと対応しないことがあります。面談回数の加算確認には、アプリケーションからの実際のテスト購入を使用してください。

## 4. Pusher（チャットのリアルタイム配信）

Pusher は、チャットメッセージを相手の画面にリアルタイムで反映するためのサービスです。

通常のメッセージ送受信自体は Pusher が未設定でも動作しますが、相手画面へのリアルタイム反映は行われません。

### 4-1. Pusher アカウントの作成

1. Pusher のアカウントを作成します。
2. ダッシュボードにログインします。
3. Channels アプリケーションを新規作成します。
4. アプリケーション名を設定します。
5. クラスターを選択します。
6. アプリケーションを作成します。

### 4-2. アプリケーション認証情報の取得

作成した Channels アプリケーションの設定画面から以下を取得します。

- App ID
- Key
- Secret
- Cluster

### 4-3. `.env` の設定

取得した情報を `.env` に設定します。

```dotenv
BROADCAST_DRIVER=pusher
PUSHER_APP_ID=取得したApp ID
PUSHER_APP_KEY=取得したKey
PUSHER_APP_SECRET=取得したSecret
PUSHER_APP_CLUSTER=取得したCluster
PUSHER_HOST=
PUSHER_PORT=443
PUSHER_SCHEME=https
```

### 4-4. 設定の反映

```bash
sail artisan config:clear
```

フロントエンドの環境変数も変更しているため、ビルドを実行します。

```bash
sail npm run build
```

開発中の場合は以下を実行します。

```bash
sail npm run dev
```

### 4-5. 動作確認

1. 異なるユーザーアカウントでログインできるようにブラウザを2つ用意します。
2. チャット画面を開きます。
3. 一方のユーザーからメッセージを送信します。
4. もう一方のユーザーの画面にメッセージがリアルタイムで反映されることを確認します。

Pusher を利用しない場合は、以下の設定のままでもメッセージの送受信が可能です。

```dotenv
BROADCAST_DRIVER=log
```

## テスト

```bash
sail artisan test                  # 全テスト実行
sail artisan test --filter=Xxx    # クラス名・メソッド名で絞り込み
```

## コード整形

Laravel Pint を使用しています。コミット前に実行してください。

```bash
sail bin pint --dirty    # 変更ファイルのみ整形
sail bin pint --test     # 整形漏れの確認（CI 相当のチェック）
```

## 使用技術

- PHP 8.5 / Laravel 10
- MySQL 8.4
- Laravel Fortify（認証）/ Laravel Sanctum（API 認証）
- Blade + Tailwind CSS + Vite（JavaScript は素の JS、フレームワーク不使用）
- PHPUnit / Laravel Pint
- league/commonmark（教材本文の Markdown レンダリング）
- Pusher（チャットのリアルタイム配信）
- Stripe（追加面談購入の Checkout / Webhook）
- Google Calendar API（コーチの面談予定連携）
- Gemini API（AI 相談機能）
- Docker（Laravel Sail）

## 環境変数

`.env.example` をコピーすると、外部サービス連携を除く基本機能をローカルで利用できます（メールは Mailpit に配信されます）。

- `PUSHER_*` — チャットのリアルタイム配信に使用します。有効にする場合は Pusher のキーを取得して設定し、`BROADCAST_DRIVER=pusher` に変更してください。未設定（既定の `BROADCAST_DRIVER=log`）でもメッセージの送受信自体は動作し、相手画面へのリアルタイム反映のみ行われません。
- `STRIPE_SECRET_KEY` — Stripe Checkout のセッション作成に使用するAPIシークレットキーです。ローカル動作確認では Stripe のテスト用APIシークレットキーを設定してください。
- `STRIPE_WEBHOOK_SECRET` — `/webhooks/stripe` で受信する Stripe イベントの署名検証に使用します。ローカルでは `stripe listen` が表示する署名シークレットを設定してください。
- `GOOGLE_CALENDAR_CLIENT_ID` — Google Calendar OAuth クライアント ID です。
- `GOOGLE_CALENDAR_CLIENT_SECRET` — Google Calendar OAuth クライアントシークレットです。
- `GOOGLE_CALENDAR_REDIRECT_URI` — Google Calendar OAuth コールバック URL です。
- `AI_CHAT_ENABLED` — AI 相談機能の有効・無効を設定します。
- `GEMINI_API_KEY` — Gemini API キーです。
- `GEMINI_MODEL` — 使用する Gemini モデルです。
- `GEMINI_TIMEOUT` — Gemini API 通信タイムアウトを設定します。
- `AI_CHAT_DAILY_LIMIT` — 1日あたりの質問回数上限です。
- `AI_CHAT_CONVERSATION_LIMIT` — 会話履歴の取得上限です。

新しい環境変数やセットアップ手順を追加した場合は、`.env.example` と本 README に追記し、チームの誰でも環境を再現できる状態を保ってください。

## 定期実行処理のメモリ最適化（T-B-02）

以下の定期実行処理は、別チケットでの対応により `chunkById(100)` を使用した分割処理が実装済みです。

| コマンド | 処理内容 | 分割件数 |
|---|---|---|
| `enrollments:fail-expired` | 目標受験日超過による自動不合格処理 | 100件 |
| `users:graduate-expired` | プラン期間満了による自動卒業処理 | 100件 |
| `meetings:auto-complete` | 終了時刻超過による面談自動完了処理 | 100件 |

対象レコードを一括取得せず、100件単位で取得・処理することで、大量レコード処理時のメモリ使用量を抑制しています。

T-B-02 の要件は既存実装で満たしているため、本チケットでは追加のコード変更を行わず、対応済みである旨を本 README に記載しています。

## 通知・メール配信の非同期化（T-A-05）

通知・メール配信および関連するイベント処理に Laravel Queue を使用しています。

通知配信や外部サービスへの通信をリクエスト処理から分離することで、画面操作時の応答時間の短縮と、一時的な配信失敗に対する信頼性の向上を図っています。

キューの保存先には既存の MySQL を使用するため、Redis などの追加サービスは不要です。

### 1. 対象機能

| 機能 | 非同期処理の内容 |
|---|---|
| チャット | メッセージ送信時のブロードキャスト |
| 質問掲示板 | 返信時のアプリ内通知・メール通知 |
| 面談予約 | 予約時のアプリ内通知・メール通知 |
| 面談キャンセル | キャンセル時のアプリ内通知・メール通知 |
| 面談リマインダー | 前日・開始1時間前のアプリ内通知・メール通知 |
| 管理者のお知らせ | 配信対象者へのアプリ内通知・メール通知 |
| コーチ担当変更 | チャットルームのメンバー同期処理 |

関連するデータベーストランザクションのコミット前にワーカーが処理を開始しないように制御しています。

トランザクションがロールバックされた場合は、対応するキュー処理も実行されないようにしています。

### 2. キューの設定

ローカルの `.env` に以下を設定してください。

```dotenv
QUEUE_CONNECTION=database
```

`.env.example` にも同じ設定を記載しています。

既存環境で `QUEUE_CONNECTION=sync` を使用している場合は、`database` に変更してください。

設定変更後は Laravel の設定キャッシュをクリアします。

```bash
sail artisan config:clear
```

自動テストでは原則として `sync` 接続を使用し、実際のキュー動作を検証する統合テストでは個別に `database` 接続を使用しています。

### 3. データベースの準備

既存の開発環境では、以下のコマンドを実行して追加マイグレーションを適用してください。

```bash
sail artisan migrate
```

キュー処理および配信履歴の管理には以下のテーブルを使用します。

| テーブル | 用途 |
|---|---|
| `jobs` | 実行待ち・実行中のJobの管理 |
| `failed_jobs` | 最終的に失敗したJobの管理 |
| `meeting_reminder_deliveries` | 面談リマインダーのチャネル別配信履歴 |
| `announcement_deliveries` | お知らせの対象者・キュー登録・チャネル別配信履歴 |

新規環境では、通常の環境構築手順に含まれるマイグレーションによって必要なテーブルが作成されます。

既存環境に追加マイグレーションを適用する際は、データを削除する `migrate:fresh` を実行する必要はありません。

### 4. キューワーカーの起動

Sail のコンテナを起動した状態で、別のターミナルから以下を実行してください。

```bash
sail artisan queue:work database --queue=default,database --timeout=60 --tries=3
```

| オプション | 内容 |
|---|---|
| `database` | データベースキュー接続を使用します。 |
| `--queue=default,database` | `default` と `database` の両方のキューを処理します。 |
| `--timeout=60` | 1回のJob実行に対するタイムアウトを60秒に設定します。 |
| `--tries=3` | Job側に個別指定がない場合の最大試行回数を3回に設定します。 |

通常の通知配信やブロードキャストには `default` キューを使用します。

コーチ担当変更時のチャットルームメンバー同期処理には `database` キューを使用します。

通知配信やチャットのリアルタイム反映を確認する際は、キューワーカーを起動したままにしてください。

ワーカーが停止している間も、データベースに登録済みのJobは実行待ちとして保持されます。ワーカーを起動すると、実行可能なJobから順次処理されます。

### 5. リトライ・タイムアウトの設定

今回の非同期化対象となるJob・通知・イベント・リスナーでは、以下の設定を使用しています。

| 項目 | 設定値 |
|---|---|
| 最大試行回数 | 3回（初回実行を含む） |
| 1回目の失敗後の待機時間 | 10秒 |
| 2回目の失敗後の待機時間 | 30秒 |
| ワーカーのタイムアウト | 60秒 |
| データベースキューの `retry_after` | 90秒 |

一時的な通信障害などでJobが失敗した場合は、設定された待機時間の経過後に再試行します。

最大試行回数に達して最終的に失敗したJobは、`failed_jobs` テーブルに記録されます。

ワーカーのタイムアウトは、キュー接続の `retry_after` より短く設定してください。

### 6. 失敗したJobの確認・再実行

失敗したJobの一覧は以下のコマンドで確認できます。

```bash
sail artisan queue:failed
```

必要に応じて Laravel のログを確認し、失敗原因を調査してください。

```text
storage/logs/
```

原因を解消した後、対象JobのUUIDを指定して再実行できます。

```bash
sail artisan queue:retry <失敗したJobのUUID>
```

すべての失敗Jobを再実行する場合は以下を使用します。

```bash
sail artisan queue:retry all
```

`queue:retry` は失敗したJobをキューへ再登録するコマンドです。実際の処理にはキューワーカーの起動が必要です。

再実行前には、失敗原因が解消されていることと、再実行対象が適切であることを確認してください。

### 7. キューワーカーの停止・再起動

ローカル開発環境でキューワーカーを停止する場合は、ワーカーを起動しているターミナルで `Ctrl+C` を実行してください。

キューワーカーは長時間稼働するプロセスであるため、アプリケーションコードや設定を変更した場合は再起動が必要です。

実行中のJobが完了した後にワーカーを終了させる場合は、以下のコマンドを使用します。

```bash
sail artisan queue:restart
```

ローカル開発環境では、ワーカーが終了したことを確認してから、再度以下のコマンドを実行してください。

```bash
sail artisan queue:work database --queue=default,database --timeout=60 --tries=3
```

### 8. 面談リマインダーの配信

面談リマインダーは既存のスケジューラーからキューに登録され、キューワーカーによって配信されます。

| 配信タイミング | スケジューラーの実行間隔 |
|---|---|
| 前日リマインダー | 毎日9時 |
| 開始1時間前リマインダー | 1分ごと |

ローカル環境でスケジューラーを稼働させる場合は、キューワーカーとは別のターミナルで以下を実行してください。

```bash
sail artisan schedule:work
```

リマインダーの配信コマンドを手動で実行することもできます。

```bash
sail artisan notifications:send-meeting-reminders --window=eve
```

```bash
sail artisan notifications:send-meeting-reminders --window=one_hour_before
```

コマンドの実行結果には、対象面談数・キュー投入成功面談数・キュー投入失敗面談数が表示されます。

キューへの投入成功は、実際の通知・メール配信の完了を意味するものではありません。

面談リマインダーの配信履歴は `meeting_reminder_deliveries` テーブルで管理しています。

アプリ内通知とメール通知の配信履歴を個別に保持し、再試行時には配信済みのチャネルを除外して未配信のチャネルを処理します。

### 9. 管理者のお知らせ配信

管理者がお知らせの配信操作を行うと、お知らせと配信対象者の情報を保存し、配信用Jobをキューに登録します。

キューワーカーは配信対象者を100件単位で取得し、対象者ごと・通知チャネルごとの配信Jobを登録します。

配信対象者およびチャネル別のキュー登録状況・配信状況は `announcement_deliveries` テーブルで管理します。

キュー登録済みのチャネルや配信成功済みのチャネルを記録することで、再試行時の重複登録・重複配信を抑制しています。

管理者画面の「お知らせの配信を受け付けました。」というメッセージは、配信処理の受付が完了したことを示します。すべての対象者への配信完了を示すものではありません。

配信完了件数は、アプリ内通知とメール通知の両方の配信が完了した対象者数を基に更新します。

配信待機中に削除されたユーザーは、配信処理時に存在を確認できない場合、配信対象から除外します。

すべての対象者への配信または配信対象からの除外が完了した時点で、配信完了日時を更新します。

配信に失敗したJobが残っている場合は、失敗原因を調査し、必要に応じて再実行してください。

### 10. ローカル環境での動作確認

1. Sail のコンテナを起動します。
2. `.env` の `QUEUE_CONNECTION=database` を確認します。
3. 必要なマイグレーションを適用します。
4. 別のターミナルでキューワーカーを起動します。
5. 対象機能の画面操作を行います。
6. ワーカーのターミナルでJobの実行結果を確認します。
7. アプリ内通知の表示と Mailpit へのメール配信を確認します。
8. 必要に応じて `jobs`・`failed_jobs`・配信履歴の各テーブルを確認します。

チャットのリアルタイム配信を確認する場合は、Pusher の設定も必要です。

### 11. 運用上の注意事項

- 本番環境では、Supervisor などのプロセス管理機構を利用してキューワーカーを常時稼働させることを推奨します。
- ワーカーの停止や失敗Jobの増加、実行待ちJobの滞留を監視してください。
- デプロイ時にはキューワーカーを再起動し、新しいコードと設定を反映してください。
- 面談リマインダーの定期実行には、スケジューラーの稼働も必要です。
- 配信対象者数や外部サービスの応答時間に応じて、ワーカー数・タイムアウトなどの運用設定を検討してください。
- 配信履歴によって重複配信を抑制していますが、SMTP サーバーへの送信成功直後にプロセスが異常終了した場合など、外部サービスへの送信とデータベースへの配信履歴登録を完全に一体化できないため、メールの完全な重複防止を保証するものではありません。

## 管理者ダッシュボード集計のキャッシュ化（T-A-06）

管理者ダッシュボードの集計処理に Laravel Cache を使用しています。

集計結果を一定時間キャッシュすることで、画面表示のたびに同じ集計クエリを実行することを防ぎ、データベースの負荷軽減と画面表示速度の向上を図っています。

### 1. キャッシュ対象

| 対象 | キャッシュキー |
|---|---|
| 管理者ダッシュボードの全体 KPI | `dashboard:admin:kpi` |
| 資格別修了率 | `dashboard:admin:completion_rate` |

受講生およびコーチのダッシュボードは、今回のキャッシュ化の対象外です。

既存の集計条件および集計ロジックは変更していません。

### 2. キャッシュの設定

キャッシュの有効期間（TTL）は、デフォルトで300秒（5分）に設定しています。

有効期間を変更する場合は、`.env` に以下の環境変数を設定してください。

```dotenv
DASHBOARD_ADMIN_CACHE_TTL=300
```

| 環境変数 | 内容 | デフォルト値 |
|---|---|---|
| `DASHBOARD_ADMIN_CACHE_TTL` | 管理者ダッシュボード集計キャッシュの有効期間（秒） | 300 |

`.env.example` にも同じ設定を記載しています。

設定値およびキャッシュキーは `config/dashboard.php` で管理しています。

環境変数の変更後は Laravel の設定キャッシュをクリアしてください。

```bash
sail artisan config:clear
```

既存のキャッシュドライバーを利用するため、Redis などの追加サービスは不要です。

### 3. キャッシュの更新タイミング

データの更新内容に応じて、キャッシュの即時無効化と TTL による更新を使い分けています。

| 操作・イベント | キャッシュの更新方法 |
|---|---|
| 初回受講登録 | 即時無効化 |
| 合格（修了証の受け取り） | 即時無効化 |
| 不合格（管理者による学習停止） | 即時無効化 |
| 不合格（目標受験日超過による自動不合格処理） | 即時無効化 |
| ユーザーの退会 | 即時無効化 |
| 学習再開（再挑戦） | TTL による更新 |
| 受講解除 | TTL による更新 |
| 資格情報の変更・公開状態の変更など、その他の操作 | TTL による更新 |

ここでの合格・不合格は、模擬試験の合否ではなく、資格ごとの受講ステータス（EnrollmentStatus）を指します。

即時無効化の対象となる操作では、全体 KPI と資格別修了率の両方のキャッシュを削除します。

キャッシュの削除後、次回の管理者ダッシュボード表示時に最新の集計結果を取得し、キャッシュを再生成します。

TTL による更新の対象となる操作では、既存キャッシュの有効期間が終了するまで、変更前の集計結果が表示される場合があります。

### 4. トランザクションとの整合性

キャッシュの即時無効化は `AdminDashboardCacheService` で管理しています。

データベーストランザクション内でキャッシュの無効化が要求された場合は、トランザクションのコミット成功後にキャッシュを削除します。

トランザクションがロールバックされた場合は、キャッシュの無効化を行わず、既存の集計結果を維持します。

また、管理者ダッシュボードの集計キャッシュのみを削除するため、他の機能で使用しているキャッシュには影響しません。

### 5. 自動テスト

管理者ダッシュボードのキャッシュ動作は、以下のコマンドで確認できます。

```bash
sail artisan test --filter=AdminDashboardCacheTest
```

主な検証項目は以下のとおりです。

- キャッシュの再利用による集計クエリの削減
- 設定された TTL によるキャッシュの失効
- 初回受講登録・合格・不合格・退会時の即時無効化
- 学習再開・受講解除時のキャッシュ保持
- TTL 経過後の最新集計結果の反映
- トランザクションのコミット成功後のキャッシュ無効化
- トランザクションのロールバック時のキャッシュ保持
- 他の機能で使用しているキャッシュへの影響がないこと

### 6. 運用上の注意事項

- TTL を短くすると集計結果の鮮度が向上しますが、データベースへの集計クエリの実行頻度が増加します。
- TTL を長くするとデータベースの負荷を軽減できますが、即時無効化の対象外となる操作の反映が遅くなります。
- デフォルトでは、集計結果の鮮度とデータベース負荷のバランスを考慮し、TTL を300秒に設定しています。
- キャッシュの有効期間が終了した後、次回の集計結果取得時にキャッシュが再生成されます。
- TTL の設定変更は、新しく生成されるキャッシュから適用されます。

## セキュリティ対応状況

### 1. PHP のセキュリティアップデート

Slack の全体連絡で周知された PHP の脆弱性に関する緊急セキュリティ修正に基づき、ローカル開発環境の PHP を 8.5.3 から 8.5.13 に更新しました。

Laravel Sail の PHP コンテナイメージを再ビルドすることで、セキュリティ修正が適用された PHP バージョンへ更新しています。

#### PHP バージョンの確認

```bash
sail php -v
```

#### PHP コンテナイメージの更新手順

既存の開発環境で古い PHP バージョンを使用している場合は、以下のコマンドを実行してください。

```bash
sail build --no-cache laravel.test
sail up -d --no-deps --force-recreate laravel.test
sail php -v
```

更新後は、Composer の依存パッケージが実行環境の要件を満たしていることを確認してください。

```bash
sail composer check-platform-reqs
```

今回の更新後、PHP 8.5.13 での動作および Composer のプラットフォーム要件を満たしていることを確認しています。

なお、PHP 8.5.13 は対応時点で確認したバージョンであり、リポジトリでパッチバージョンを固定しているわけではありません。今後もセキュリティ情報に応じて適切なバージョンへ更新してください。

### 2. npm パッケージの脆弱性

クローンテスト時に、以下のコマンドを使用して npm パッケージの脆弱性を調査しました。

```bash
sail npm audit
```

#### 調査結果

| 重要度 | 検出件数 |
|---|---:|
| Critical（重大） | 1件 |
| High（高） | 10件 |
| Moderate（中） | 5件 |
| Low（低） | 0件 |
| 合計 | 16件 |

主な対象パッケージは以下のとおりです。

- Vite
- axios
- DOMPurify
- PostCSS
- esbuild
- その他の間接依存パッケージ

Critical に分類された脆弱性は Vite に関連するものであり、ネットワークに公開された開発サーバーにおけるリモートコード実行に関する脆弱性です。

クローンテストでは `sail npm run dev` を使用せず、`sail npm run build` によって生成されたビルド済みアセットを使用して動作確認を実施しました。

また、以下のコマンドを使用して、依存パッケージの更新による修正可能性および影響範囲を調査しました。

```bash
sail npm audit fix --dry-run --json
```

調査の結果、一部の脆弱性の修正にはメジャーバージョンの変更を伴う可能性があることを確認しました。

#### 対応方針

今回の模擬案件ではバックエンドのみを担当範囲としているため、フロントエンドおよび開発・ビルド環境への影響を考慮し、npm パッケージの更新は実施していません。

PM に確認した結果、今回の対応範囲外として調査および報告のみを行い、本 README に対応状況を記載する方針となりました。

クローンテストでは、既存の依存パッケージ構成のまま以下の処理が正常に完了することを確認しています。

- npm パッケージのインストール
- フロントエンドのビルド
- 管理者・コーチ・受講生のログインおよびダッシュボード表示
- 全件自動テスト（1961件 PASS、5588 assertions）

これらの動作確認は、検出された脆弱性が解消されていることを保証するものではありません。
