# FreshRSS AI Notifications

Version: **0.1.0 (first milestone / early alpha)**

A per-user FreshRSS extension that evaluates newly imported articles against a natural-language interest profile using an OpenAI Chat Completions-compatible endpoint.

## Compatibility

This early release is implemented for PostgreSQL, which is the database backend used by the target FreshRSS installation. SQLite and MySQL/MariaDB schema support have not been implemented or tested yet. FreshRSS itself must provide its normal PHP PDO PostgreSQL driver.

## What 0.1.0 does

- Stores API settings and each user's natural-language interests in that user's FreshRSS configuration.
- Queues new article identifiers during `EntryBeforeAdd`; it does not make an AI request during feed import.
- Processes a bounded number of queued items during `FreshrssUserMaintenance` (the next actualizer pass).
- Reads the article's existing FreshRSS feed content only. It does not fetch or scrape the publisher's website.
- Stores score, topics, explanation, interest matches, model, and content hash in per-user PostgreSQL tables.
- Optionally applies FreshRSS tags in the reserved `AI: ` namespace; existing non-AI tags are preserved.
- Retries transient/unavailable jobs with backoff and marks jobs failed after five unsuccessful attempts. It also recovers jobs left processing if the worker or container stops unexpectedly.

## Not included yet

ntfy delivery, Like/Dislike action endpoints, preference learning from feedback, classification history UI, and a manual reclassification interface are planned for later milestones. The `AI: Notify` tag is a classification result only; it does not send a notification in this version.

## Installation

1. Extract `xExtension-AINotifications` into the FreshRSS `extensions/` directory.
2. In FreshRSS, open **Configuration → Extensions**.
3. Enable **AI Notifications** for the desired user(s). This is a user extension, so each account has independent settings and data.
4. Open its configuration page and enter:
   - API base URL, e.g. `https://your-openai-compatible-host/v1`
   - API key (leave blank if not required)
   - Model identifier
   - A natural-language description of the articles you want to see
5. Save settings. New articles arriving after the extension is enabled and configured are queued during import and classified on a subsequent actualizer run. Version 0.1.0 does not backfill or reclassify articles that were already in FreshRSS.

The extension uses FreshRSS's existing database connection. For PostgreSQL, FreshRSS's own `Minz_ModelPdo` automatically applies the current user's table prefix to the extension's `_ai_notifications_*` tables. It does not create a separate database or require changes to `data/config.php`.

## Scheduling

The extension uses `FreshrssUserMaintenance`. FreshRSS invokes this during an actualizer run before refreshing feeds for that user. Therefore an article imported in one pass is eligible for classification on the next pass. With a five-minute cron this usually means up to roughly one cron interval of additional latency, plus any queue backlog.

The batch size is configurable per user (1–20; default 5). If the queue grows, increase it gradually while watching API usage and actualizer duration.

## Tags

`AI: ` is a reserved namespace. When tags are enabled, the extension replaces only tags with this prefix and preserves all other tags. Suggested subjects are added as `AI: <topic>`. Articles at or above the configured threshold also receive `AI: Notify`.

## Operational notes

- This is an early alpha. Test it with one FreshRSS user before enabling it for other accounts.
- The API key is stored in that user's FreshRSS configuration using FreshRSS's normal extension configuration mechanism. Protect the FreshRSS data directory and PostgreSQL backups accordingly.
- The HTTP request uses FreshRSS's HTTP utility and therefore inherits FreshRSS's SSRF/network safety restrictions. Private/LAN destinations are blocked by default. If your AI endpoint is on the LAN, add only its exact `host:port` to **System configuration → Internal host allowlist** (or the `INTERNAL_HOST_ALLOWLIST` environment variable), for example `192.168.1.50:3000`. Avoid `*`: it disables the protection for all destinations. See the [FreshRSS access-control documentation](https://freshrss.github.io/FreshRSS/en/admins/09_AccessControl.html).
- The queue and result tables are per-user. Disabling the extension does not drop them, so re-enabling does not discard the user's history.
- Uninstalling/removing the extension does not currently remove its tables. This is deliberate for the alpha release to avoid accidental data loss.

## Current schema

- `_ai_notifications_queue`
- `_ai_notifications_results`

These logical names are automatically prefixed by FreshRSS with the current user's database prefix. On the user's PostgreSQL installation they become names such as `james_ai_notifications_queue`.
