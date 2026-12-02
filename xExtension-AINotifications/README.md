# FreshRSS AI Notifications
Classify new FreshRSS articles in selected categories/feeds against a natural-language interest profile, then send qualifying articles to ntfy, a JSON Webhook, or both.

## ntfy notifications
Enable **Send qualifying articles to ntfy** in the extension settings, then enter your ntfy topic. The server defaults to `https://ntfy.sh`; self-hosted servers and an optional Bearer access token are supported.

Notifications are sent after classification for articles whose score meets the configured minimum relevance score. The default notification template is:
```text
Title: {source} - {title}
Body: {content}
Feed icon: included by default; can be turned off in settings
```

Templates support {source} / {feed_name}, {title}, {content} / {body}, {url} / {link}, {date}, {date_published}, {date_timestamp}, {author}, {feed_url}, {tags}, and {user}. Article content is converted from HTML to plain text, and the final notification is shortened to 4,000 bytes when needed.

Notifications can open either the article in FreshRSS or the original article URL when clicked. Two optional buttons can be enabled in the notification and configured to send "More like this" or "Less like this" feedback, or open the FreshRSS or original article URL.

Feedback buttons use a signed HTTP action to deliver silently without user interaction. Install and enable the companion system extension `xExtension-AINotificationsFeedbackAPI` and enable FreshRSS API access under **Administration → Authentication**. After saving feedback, the helper asks ntfy to update the same notification without its action buttons. This works on ntfy clients that support notification updates; if that update fails, the feedback is still saved and the buttons may remain.

## Webhook

Enable **Send qualifying articles to a Webhook** and enter a receiver URL. The extension sends one JSON POST for each article at or above the relevance threshold. The GReader-style article fields stay at the JSON root; `ai_notifications` contains the AI decision, and `feedback` contains the callback endpoint and signed `good` / `bad` request bodies.

An optional shared secret is sent as `X-FreshRSS-Pass`. The receiver can ignore that header if it does not use authentication.

To return feedback, POST one of the signed objects in `feedback.actions.good` or `feedback.actions.bad` to `feedback.endpoint`. The callback requires the companion system extension `xExtension-AINotificationsFeedbackAPI` and FreshRSS API access. Webhook feedback is saved without changing an ntfy notification.

This is a fixed JSON layout. A receiver such as n8n can map its fields into its own workflow.

### Classification
The extension uses an OpenAI-compatible chat completions API to score new articles against the saved interest profile and system prompt. An optional fallback provider can be configured to be used in event of a failure from the primary model. Classification results and user feedback are stored per FreshRSS user, while the database queue keeps model requests outside the feed import transaction.

#### Feedback-guided scoring

Feedback is included as a secondary signal in future classification requests. Each example includes the score out of 10 and the notify/skip decision recorded when the feedback was saved, so the model can interpret “More like this” and “Less like this” relative to its earlier score. Your current written interests and avoidances remain the primary preference source.

By default, feedback is eligible for scoring for 365 days. Set the maximum age to `0` to keep it eligible indefinitely. Up to the 20 most recent eligible examples are included in each request. Expired feedback remains in the history but is no longer sent to the model. This does not fine-tune or permanently change the model.