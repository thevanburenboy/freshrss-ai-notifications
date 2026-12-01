# AI Notifications Feedback API

This companion FreshRSS extension provides the signed endpoint used by ntfy feedback buttons. Install this folder alongside `xExtension-AINotifications` in FreshRSS' `extensions/` directory, then enable it as a system extension.

The FreshRSS API must also be enabled under **Administration → Authentication**. Requests use a per-user HMAC signature created by AI Notifications; no FreshRSS API password is embedded in ntfy actions.

After feedback is saved, the helper publishes a sequence update to the same ntfy notification with the original title, text, icon, and click target but no actions. ntfy clients that support notification updates can remove the buttons while keeping the notification visible. The helper returns success for saved feedback even when ntfy cannot apply the update.
