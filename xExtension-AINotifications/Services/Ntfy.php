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

		$titleTemplate = $this->extension->getUserConfigurationString('ntfy_title_template')
			?? self::DEFAULT_TITLE_TEMPLATE;
		$notificationTitle = $this->renderTemplate($titleTemplate, $entry);
		$notificationTitle = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $notificationTitle) ?? '';
		$notificationTitle = trim($notificationTitle);

		$clickUrl = '';
		if ($this->extension->getUserConfigurationBool('ntfy_click_enabled') ?? true) {
			$clickTarget = $this->extension->getUserConfigurationString('ntfy_click_target') ?? 'original';
			$clickUrl = $this->articleUrl($entry, $clickTarget);
		}

		$actions = $this->configuredActions($entry);

		$publishPayload = [
			'topic' => $topic,
			'message' => $message,
			'title' => mb_substr($notificationTitle, 0, 250),
		];

		if ($clickUrl !== '') {
			$publishPayload['click'] = $clickUrl;
		}
		if ($actions !== []) {
			$publishPayload['actions'] = $actions;
		}

		if ($this->extension->getUserConfigurationBool('ntfy_include_icon') ?? true) {
			$feed = $entry->feed();
			$iconUrl = $feed?->favicon(absolute: true) ?? '';
			if ($iconUrl !== '' && filter_var($iconUrl, FILTER_VALIDATE_URL) !== false) {
				$publishPayload['icon'] = $iconUrl;
			}
		}

		$headers = [
			'Content-Type: application/json',
			'Accept: application/json',
		];
		$token = trim($this->extension->getUserConfigurationString('ntfy_token') ?? '');
		if ($token !== '') {
			$headers[] = 'Authorization: Bearer ' . $token;
		}

		$response = FreshRSS_http_Util::httpGet(
			$serverUrl,
			null,
			'json',
			[],
			[
				CURLOPT_POST => true,
				CURLOPT_POSTFIELDS => json_encode(
					$publishPayload,
					JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
				),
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

	/** @return list<array{action:string,label:string,url:string,clear:bool}> */
	private function configuredActions(FreshRSS_Entry $entry): array {
		$slots = [
			[
				$this->extension->getUserConfigurationBool('ntfy_left_button_enabled') ?? false,
				$this->extension->getUserConfigurationString('ntfy_left_button_action') ?? 'good',
			],
			[
				$this->extension->getUserConfigurationBool('ntfy_right_button_enabled') ?? false,
				$this->extension->getUserConfigurationString('ntfy_right_button_action') ?? 'bad',
			],
		];

		$actions = [];
		foreach ($slots as [$enabled, $choice]) {
			if (!$enabled) {
				continue;
			}

			$label = '';
			$url = '';

			switch ($choice) {
				case 'good':
					$label = 'More like this';
					$url = $this->feedbackUrl($entry, 'good');
					break;
				case 'bad':
					$label = 'Less like this';
					$url = $this->feedbackUrl($entry, 'bad');
					break;
				case 'freshrss':
					$label = 'Open in FreshRSS';
					$url = $this->articleUrl($entry, 'freshrss');
					break;
				case 'original':
					$label = 'Open original article';
					$url = $this->articleUrl($entry, 'original');
					break;
			}

			if ($url !== '') {
				$actions[] = [
					'action' => 'view',
					'label' => $label,
					'url' => $url,
					'clear' => true,
				];
			}
		}

		return $actions;
	}

	private function articleUrl(FreshRSS_Entry $entry, string $target): string {
		if ($target === 'freshrss') {
			$entryId = $entry->id();
			if (!ctype_digit($entryId) || $entryId === '0') {
				return '';
			}

			return Minz_Url::display(
				[
					'c' => 'index',
					'a' => 'normal',
					'params' => [
						'search' => 'e:' . $entryId,
						'state' => FreshRSS_Entry::STATE_ALL,
					],
				],
				'uri',
				true
			);
		}

		if ($target !== 'original') {
			return '';
		}

		$url = html_entity_decode($entry->link(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
		return in_array($scheme, ['http', 'https'], true) ? $url : '';
	}

	private function feedbackUrl(FreshRSS_Entry $entry, string $feedback): string {
		$username = Minz_User::name() ?? '';
		$secret = $this->extension->getUserConfigurationString('ntfy_feedback_secret') ?? '';
		if ($username === '' || $secret === '') {
			return '';
		}

		$feedId = $entry->feedId();
		$guid = $entry->guid();
		$entryId = $entry->id();
		$signature = AINotificationsExtension::feedbackSignature(
			$username,
			$feedId,
			$guid,
			$entryId,
			$feedback,
			$secret
		);

		return Minz_Url::display(
			[
				'c' => 'extension',
				'a' => 'configure',
				'params' => [
					'e' => $this->extension->getName(),
					'ntfy_feedback' => $feedback,
					'ntfy_feedback_feed_id' => $feedId,
					'ntfy_feedback_guid' => $guid,
					'ntfy_feedback_entry_id' => $entryId,
					'ntfy_feedback_signature' => $signature,
				],
			],
			'uri',
			true
		);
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
