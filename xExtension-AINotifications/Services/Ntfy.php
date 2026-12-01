<?php

declare(strict_types=1);

/** Sends classified articles to a configured ntfy topic. */
final class AINotificationsNtfy {
	private const MAX_MESSAGE_BYTES = 4000;
	private const DEFAULT_SERVER_URL = 'https://ntfy.sh';
    private const DEFAULT_TITLE_TEMPLATE = '{source} - {title}';
	private const DEFAULT_TEMPLATE = "{content}";

	public function __construct(private readonly AINotificationsExtension $extension) {}

	public function send(FreshRSS_Entry $entry): void {
		try {
			$this->sendConfigured($entry);
		} catch (Throwable $e) {
			// Delivery errors must not requeue classification or cause duplicate AI work.
			Minz_Log::warning('AI Notifications ntfy request failed unexpectedly.');
		}
	}

	private function sendConfigured(FreshRSS_Entry $entry): void {
		if (!($this->extension->getUserConfigurationBool('ntfy_enabled') ?? false)) {
			return;
		}

		$topic = trim($this->extension->getUserConfigurationString('ntfy_topic') ?? '');
		if ($topic === '') {
			return;
		}

		$serverUrl = rtrim(
			trim($this->extension->getUserConfigurationString('ntfy_server_url') ?? self::DEFAULT_SERVER_URL),
			'/'
		);
		$template = $this->extension->getUserConfigurationString('ntfy_template') ?? self::DEFAULT_TEMPLATE;
		$message = $this->renderTemplate($template, $entry);
		if ($message === '') {
			return;
		}
		if (strlen($message) > self::MAX_MESSAGE_BYTES) {
			$message = mb_strcut($message, 0, self::MAX_MESSAGE_BYTES - 3, 'UTF-8') . '…';
		}

        $feed = $entry->feed();
        $titleTemplate = $this->extension->getUserConfigurationString('ntfy_title_template')
            ?? self::DEFAULT_TITLE_TEMPLATE;
        $notificationTitle = $this->renderTemplate($titleTemplate, $entry);
        $notificationTitle = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $notificationTitle) ?? '';
        $notificationTitle = trim($notificationTitle);
        $notificationTitle = trim(preg_replace('/[\r\n]+/u', ' ', $source . ' - ' . $articleTitle) ?? '');

        $headers = [
            'Content-Type: text/plain; charset=utf-8',
            'Accept: application/json',
            'Title: ' . mb_substr($notificationTitle, 0, 250),
        ];
        if ($this->extension->getUserConfigurationBool('ntfy_include_icon') ?? true) {
            $feed = $entry->feed();
            $iconUrl = $feed?->favicon(absolute: true) ?? '';
            if ($iconUrl !== '' && filter_var($iconUrl, FILTER_VALIDATE_URL) !== false) {
                $headers[] = 'Icon: ' . $iconUrl;
            }
        }
		$token = trim($this->extension->getUserConfigurationString('ntfy_token') ?? '');
		if ($token !== '') {
			$headers[] = 'Authorization: Bearer ' . $token;
		}

		$response = FreshRSS_http_Util::httpGet(
			$serverUrl . '/' . rawurlencode($topic),
			null,
			'json',
			[],
			[
				CURLOPT_POST => true,
				CURLOPT_POSTFIELDS => $message,
				CURLOPT_HTTPHEADER => $headers,
				CURLOPT_CONNECTTIMEOUT => 5,
				CURLOPT_TIMEOUT => 10,
			]
		);

		$status = is_numeric($response['status'] ?? null) ? (int)$response['status'] : 0;
		if (($response['fail'] ?? true) || $status < 200 || $status >= 300) {
			Minz_Log::warning('AI Notifications ntfy request failed (HTTP ' . $status . ').');
		}
	}

	private function renderTemplate(string $template, FreshRSS_Entry $entry): string {
		$feed = $entry->feed();
		$timestamp = (int)$entry->date(true);
		$feedName = html_entity_decode($feed?->name() ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$title = html_entity_decode($entry->title(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$url = html_entity_decode($entry->link(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$content = $this->plainText($entry->content());

		$values = [
			'{source}' => $feedName,
			'{feed_name}' => $feedName,
			'{title}' => $title,
			'{url}' => $url,
			'{link}' => $url,
			'{content}' => $content,
			'{body}' => $content,
			'{date}' => date(DATE_ATOM, $timestamp),
			'{date_published}' => date(DATE_ATOM, $timestamp),
			'{date_timestamp}' => (string)$timestamp,
			'{author}' => html_entity_decode($entry->authors(true), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
			'{feed_url}' => html_entity_decode($feed?->url() ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'),
			'{tags}' => html_entity_decode($entry->tags(true), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
			'{user}' => Minz_User::name() ?? '',
		];

		return trim(strtr($template, $values));
	}

	private function plainText(string $html): string {
		$html = preg_replace('#<\s*(script|style)\b[^>]*>.*?</\s*\1\s*>#is', ' ', $html) ?? $html;
		$html = preg_replace('#<\s*(br\b|/p\b|/div\b|/li\b|/h[1-6]\b|/blockquote\b|/tr\b)[^>]*>#i', "\n", $html) ?? $html;
		$text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = str_replace("\xc2\xa0", ' ', $text);
		$text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
		$text = preg_replace('/ *\n */u', "\n", $text) ?? $text;
		$text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;
		return trim($text);
	}
}