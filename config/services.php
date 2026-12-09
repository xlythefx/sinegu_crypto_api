<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Binance's own published fee schedule — not a credential, but a figure the
    // exchange sets and can change, so it lives in config rather than in code.
    //
    // `taker_fee_rate` is the USDⓈ-M futures TAKER commission per side (0.05%
    // at VIP 0). Taker is the only rate that applies: the engine places market
    // orders exclusively. App\Services\Pnl\TradingFee charges it on both legs of
    // a close, which is what makes a stored trade match what the customer sees
    // in the Binance app. Raise it here if the account's VIP tier or a BNB
    // discount ever changes what we actually pay.
    'binance' => [
        'taker_fee_rate' => (float) env('BINANCE_TAKER_FEE_RATE', 0.0005),
    ],

    // Same figure for Bybit USDT perpetuals (category=linear): standard TAKER
    // commission 0.055% per side at VIP 0 — the highest of the three, so a
    // Bybit estimate that silently fell back to Binance's 0.05% would understate
    // every fee. Like the others this is only the estimate; the receipts ledger
    // replaces it with the actual charge (FeeRebase) once the close's
    // executions are attributed. Must stay equal to the engine's
    // hooks.TAKER_FEE_RATES['bybit'], which the Telegram exit percentage uses.
    'bybit' => [
        'taker_fee_rate' => (float) env('BYBIT_TAKER_FEE_RATE', 0.00055),
    ],

    // Same figure for MEXC USDT-M futures: standard TAKER commission 0.02% per
    // side. Many MEXC pairs run 0-fee promotions, so this estimate can overstate
    // the fee on those — the receipts ledger replaces it with the actual charge
    // (FeeRebase) as soon as the close's fills are attributed, exactly as for
    // Binance. ExchangeSchema maps the exchange name to this key.
    'mexc' => [
        'taker_fee_rate' => (float) env('MEXC_TAKER_FEE_RATE', 0.0002),
    ],

    // The Python trading engine (trading-flask, package binance_abcd).
    //
    // `secret`          — engine -> API auth (X-Engine-Secret, VerifyEngineSecret).
    // `webhook_secrets` — API/TradingView -> engine auth, keyed by exchange so
    //                     bybit/mexc can each carry their own token when their
    //                     engines land. binance = BINANCE_ABCD_WEBHOOK_SECRET on
    //                     the engine side. Stays server-side: the manual-trade
    //                     proxy signs with it and only ever shows a masked copy.
    // `targets`         — the only engine URLs the proxy may post to. Admins pick
    //                     a key, never a URL, so no arbitrary host can be reached.
    'engine' => [
        'secret' => env('ENGINE_SECRET'),
        // API -> engine /admin/* auth (X-Admin-Secret): the engine's OWN
        // box-local token, BINANCE_ABCD_ADMIN_SECRET on its side, written by
        // the deploy script. Null falls back to webhook_secrets.binance
        // (EngineCache::adminSecret) — the same fallback the engine applies
        // while its key is unset, so either side can roll out first.
        'admin_secret' => env('ENGINE_ADMIN_SECRET'),
        // systemd unit name for the local engine service (AdminEngineController,
        // Admin → Services).
        'service' => env('ENGINE_SERVICE', 'sinegualerts-engine'),
        // null = auto-detect (Linux only); tests override to fake availability.
        'systemd' => env('ENGINE_SYSTEMD'),
        // The engine's deposit gate (BINANCE_ABCD_MIN_DEPOSIT in trading-flask);
        // mirrored here only so the admin customer funnel can say who passes it.
        'min_deposit' => (float) env('ENGINE_MIN_DEPOSIT', 1000),
        'webhook_secrets' => [
            // Legacy ENGINE_WEBHOOK_SECRET stays as a fallback so already-deployed
            // .env files keep working until they're renamed.
            'binance' => env('BINANCE_ENGINE_WEBHOOK_SECRET', env('ENGINE_WEBHOOK_SECRET')),
            // Same engine process serves every venue's webhook path, so the
            // token is the same unless a venue is ever split into its own engine.
            'bybit' => env('BYBIT_ENGINE_WEBHOOK_SECRET', env('BINANCE_ENGINE_WEBHOOK_SECRET', env('ENGINE_WEBHOOK_SECRET'))),
            'mexc' => env('MEXC_ENGINE_WEBHOOK_SECRET', env('BINANCE_ENGINE_WEBHOOK_SECRET', env('ENGINE_WEBHOOK_SECRET'))),
        ],
        // The TEST feed's webhook token (WebhookPaths::TEST — tester-owned
        // accounts only). Must equal the engine's BINANCE_ABCD_TEST_WEBHOOK_SECRET.
        // Deliberately its own value with NO fallback to the main secret: the
        // whole point of the test feed is that a provider holding this token
        // can never reach a customer's account, and a fallback would make the
        // two tokens one. Empty = the console cannot send a test signal.
        'test_webhook_secret' => env('ENGINE_TEST_WEBHOOK_SECRET'),
        // The SUB-MASTER feed's token (WebhookPaths::SUBMASTER — sub-master-
        // owned accounts only, 2026-11-18). Must equal the engine's
        // BINANCE_ABCD_SUBMASTER_WEBHOOK_SECRET; no fallback, same reason.
        'submaster_webhook_secret' => env('ENGINE_SUBMASTER_WEBHOOK_SECRET'),
        'targets' => [
            'local' => env('ENGINE_URL_LOCAL', 'http://127.0.0.1:5010'),
            'prod' => env('ENGINE_URL_PROD', 'http://127.0.0.1:5010'),
        ],
        // The public origin TradingView (or any other signal provider) posts
        // to on prod — nginx proxies exactly the WebhookPaths paths from it to
        // the engine. Shown on Admin → Webhooks; never used to send anything.
        'public_webhook_base' => env('ENGINE_PUBLIC_WEBHOOK_BASE', 'https://pixel-alpha.com'),
        // The outbound address the exchange sees when this box calls it — what
        // a user must allow-list on their API key. Shown verbatim in the
        // "key blocked" modal, so it must be the IP, never a URL.
        'public_ip' => env('ENGINE_PUBLIC_IP', '2.24.139.176'),
        // `engine:watch` (high-risk alert when the engine stops answering).
        // On by default in production only, so a laptop without the engine
        // never raises one.
        'health_watch' => (bool) env('ENGINE_HEALTH_WATCH', env('APP_ENV') === 'production'),
    ],

    // The landing page's quote strip (PublicMarketController). Binance's own
    // public market data for the USDⓈ-M perpetuals the product trades — nothing
    // of ours, so the percentages-only rule that governs the track record does
    // not apply here.
    //
    // `symbols`         — what the strip shows and in what order. A config
    //     change, not a frontend deploy. Each one costs weight 1 per cache
    //     window; the no-symbol form of the same endpoint costs 40, so it is
    //     never used.
    // `funding_symbol`  — the ONE pair whose funding rate the strip prints.
    //     Independent of the list: it is the traded pair, not a quote.
    'market' => [
        'symbols' => array_values(array_filter(array_map(
            fn ($s) => strtoupper(trim($s)),
            explode(',', (string) env(
                'PUBLIC_MARKET_SYMBOLS',
                // The ten most-traded USDⓈ-M perps, LTC last so the funding
                // item lands beside its own quote.
                'BTCUSDT,ETHUSDT,SOLUSDT,XRPUSDT,BNBUSDT,DOGEUSDT,ADAUSDT,AVAXUSDT,LINKUSDT,LTCUSDT',
            )),
        ))),
        'funding_symbol' => strtoupper(trim((string) env('PUBLIC_MARKET_FUNDING_SYMBOL', 'LTCUSDT'))),
        // The landing hero's live order book. `limit` is what Binance charges
        // depth by (100 → weight 5); `ttl` is the whole cost knob — at 5s it is
        // ~60 weight/min, forever and regardless of traffic, since it is our IP
        // that reads and not the visitor's.
        'order_book' => [
            'symbol' => env('PUBLIC_ORDER_BOOK_SYMBOL', 'BTCUSDT'),
            'label' => env('PUBLIC_ORDER_BOOK_LABEL', 'BTC-PERP'),
            'limit' => (int) env('PUBLIC_ORDER_BOOK_LIMIT', 100),
            'ttl' => (int) env('PUBLIC_ORDER_BOOK_TTL', 5),
        ],

        'base_url' => env('PUBLIC_MARKET_BASE_URL', 'https://fapi.binance.com'),
        'timeout' => (int) env('PUBLIC_MARKET_TIMEOUT', 4),
        'connect_timeout' => (int) env('PUBLIC_MARKET_CONNECT_TIMEOUT', 3),
        // WAMP ships no CA bundle; the TRON one is the same file.
        'ca_bundle' => env('PUBLIC_MARKET_CACERT', env('TRON_CACERT')),
    ],

    'track_record' => [
        // Since 2026-12-01 the PUBLISHED track record is in UTC days, like
        // every % on the platform (PublicStatsController::TIMEZONE, fixed in
        // code so no box can flip it). This key only dates the Creatives
        // weekly-recap plan on the team's calendar.
        'timezone' => env('TRACK_RECORD_TIMEZONE', 'Asia/Manila'),
    ],

    // "Sign in with Discord" + the bot that grants server roles from account
    // state (App\Services\Discord). Two credential sets, two switches:
    //
    // `client_id` / `client_secret` — the OAuth app. Both set = the login flow
    //     WORKS (a developer can rehearse it on prod via /auth/discord/start).
    // `login_public`   — whether the button is SHOWN on /auth. A rollout switch,
    //     not a security gate: the flow is reachable by URL while it is false,
    //     and an early sign-up merely lands in the pending queue like any other.
    // `redirect_uris`  — the allow-list a client-sent redirect_uri is checked
    //     against (CSV). Both the prod origin and localhost:5173 are registered
    //     with Discord, so a local SPA on the prod API still round-trips.
    // `bot_token` / `guild_id` — the server-side bot. Without them the login
    //     still works; nobody is joined or given a role.
    // `role_member_id` / `role_trader_id` — the roles DiscordRoleSync manages:
    //     Member while status = active, Trader while a live (demo = 0) exchange
    //     account is connected. An empty id turns that rule off; the bot never
    //     touches a role it was not given.
    'discord' => [
        'client_id' => env('DISCORD_CLIENT_ID'),
        'client_secret' => env('DISCORD_CLIENT_SECRET'),
        'redirect_uris' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('DISCORD_REDIRECT_URIS', 'http://localhost:5173/auth/discord/callback')),
        ))),
        'login_public' => filter_var(env('DISCORD_LOGIN_PUBLIC', false), FILTER_VALIDATE_BOOLEAN),
        'bot_token' => env('DISCORD_BOT_TOKEN'),
        'guild_id' => env('DISCORD_GUILD_ID'),
        'role_member_id' => env('DISCORD_ROLE_MEMBER_ID'),
        'role_trader_id' => env('DISCORD_ROLE_TRADER_ID'),
        // Discord blocks requests without a `DiscordBot (url, version)` agent.
        'user_agent' => env('DISCORD_USER_AGENT', 'DiscordBot (https://pixel-alpha.com, 1.0)'),
        'timeout' => (int) env('DISCORD_TIMEOUT', 5),
        'connect_timeout' => (int) env('DISCORD_CONNECT_TIMEOUT', 3),
        // WAMP ships no CA bundle; the TRON one is the same file.
        'ca_bundle' => env('DISCORD_CACERT', env('TRON_CACERT')),
    ],

    // The read-only AI connector (POST /api/mcp, Admin → AI Access). Only the
    // URL the admin page tells the connector to use; empty = the request's own
    // origin + /api, which is right behind nginx on the live box.
    'ai_access' => [
        'public_url' => env('AI_ACCESS_PUBLIC_URL'),
    ],

    // Admin → Creatives: image / video generation for the marketing team
    // (App\Services\Creatives\HiggsfieldGateway). Both key halves set =
    // configured. They are never printed, logged or returned — diagnostics
    // are presence booleans. phpunit.xml pins both empty so the suite can
    // never reach the real API (a submit spends real money).
    'higgsfield' => [
        'key_id' => env('HIGGSFIELD_KEY_ID'),
        'key_secret' => env('HIGGSFIELD_KEY_SECRET'),
        'base_url' => env('HIGGSFIELD_API_BASE', 'https://api.higgsfield.ai'),
        'timeout' => (int) env('HIGGSFIELD_TIMEOUT', 20),
        'connect_timeout' => (int) env('HIGGSFIELD_CONNECT_TIMEOUT', 5),
        // WAMP ships no CA bundle; the TRON one is the same file.
        'ca_bundle' => env('HIGGSFIELD_CACERT', env('TRON_CACERT')),
    ],

    // Admin → Creatives' AI writer (App\Services\Creatives\ClaudeWriter, the
    // official Anthropic PHP SDK). `configured` = a key is set. The key is
    // product identity like Higgsfield's: never printed, logged or returned.
    // Every call counts against the Creatives monthly cap (CreativeBudget).
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'model' => env('CREATIVES_AI_MODEL', 'claude-opus-5-5'),
        'effort' => env('CREATIVES_AI_EFFORT', 'medium'),
        // Seconds the HTTP client waits for one answer (thinking included).
        // Capped at 45 in ClaudeWriter: with one retry that stays under
        // Cloudflare's 100 s cut-off for the browser's request.
        'timeout' => (int) env('CREATIVES_AI_TIMEOUT', 45),
        // WAMP ships no CA bundle; the TRON one is the same file.
        // `?:` rather than env()'s default, so an EMPTY ANTHROPIC_CACERT= line still falls back.
        'ca_bundle' => env('ANTHROPIC_CACERT') ?: env('TRON_CACERT'),
    ],

    // The developer error bot (2026-11-22, @errorpixel_bot): trading problems
    // and high-risk alerts go to ONE private chat — Christian's DM, whose chat
    // id is also his Telegram user id, so `chat_id` is both where messages go
    // and the only person whose button taps count. A separate bot from the
    // engine's on purpose: this token can never post to the public channel.
    // Off unless token AND chat id are set; the webhook (button taps) also
    // needs `webhook_secret`, which Telegram echoes in a header on every call.
    // Box-local like ENGINE_SECRET: never mirrored, so a local box never DMs.
    // Admin → Services (ServiceBoard / HostProbe): read the box's systemd, /proc
    // and logs? null = auto (Linux only); tests force it on with a fake probe.
    'board' => [
        'host' => env('SERVICE_BOARD_HOST'),
    ],

    'dev_bot' => [
        'token' => env('DEV_BOT_TOKEN'),
        'chat_id' => env('DEV_BOT_CHAT_ID'),
        'webhook_secret' => env('DEV_BOT_WEBHOOK_SECRET'),
        // The PC agent's key (X-Devbot-Agent-Key) for /api/devbot/agent/*:
        // claiming jobs and reporting back. Empty = the agent API is shut.
        'agent_key' => env('DEV_BOT_AGENT_KEY'),
        'base_url' => env('DEV_BOT_API_BASE', 'https://api.telegram.org'),
        'site_url' => env('DEV_BOT_SITE_URL', 'https://pixel-alpha.com'),
        'ca_bundle' => env('DEV_BOT_CACERT') ?: env('TRON_CACERT'),
    ],
];
