# FreshRSS AI Notifications
Classify new FreshRSS articles in selected categories/feeds against a natural language interest profile and send high-scoring articles to ntfy or n8n (coming soon).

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

Feedback buttons use a signed HTTP action, so tapping one sends feedback without opening a browser or clearing the notification. Install and enable the companion system extension `xExtension-AINotificationsFeedbackAPI` and enable FreshRSS API access under **Administration → Authentication**. After saving feedback, the helper asks ntfy to update the same notification without its action buttons. This works on ntfy clients that support notification updates; if that update fails, the feedback is still saved and the buttons may remain.

### Classification
The extension uses an OpenAI-compatible chat completions API to score new articles against the saved interest profile and system prompt. An optional fallback provider can be configured to be used in event of a failure from the primary model. Classification results and user feedback are stored per FreshRSS user, while the database queue keeps model requests outside the feed import transaction.
