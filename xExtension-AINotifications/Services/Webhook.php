<?php

declare(strict_types=1);

/** Sends AI-approved articles to a configured JSON webhook. */
final class AINotificationsWebhook {
	public function __construct(private readonly AINotificationsExtension $extension) {}

	/**
	 * @param array{score:int,topics:list<string>,reason:string,interest_matches:list<string>,provider:string,model:string} $classification
	 */
	public function send(FreshRSS_Entry $entry, array $classification, int $threshold, bool $isUpdate = false): void {
		try {
			$this->sendConfigured($entry, $classification, $threshold, $isUpdate);
		} catch (Throwable) {
			// Delivery errors must not requeue classification or cause duplicate AI work.
			Minz_Log::warning('AI Notifications webhook request failed unexpectedly.');
		}
	}

	/**
	 * @param array{score:int,topics:list<string>,reason:string,interest_matches:list<string>,provider:string,model:string} $classification
	 */
	private function sendConfigured(FreshRSS_Entry $entry, array $classification, int $threshold, bool $isUpdate): void {
		if (!($this->extension->getUserConfigurationBool('webhook_enabled') ?? false)) {
			return;
		}

		$url = trim($this->extension->getUserConfigurationString('webhook_url') ?? '');
		if ($url === '') {
			return;
		}

		// Keep FreshRSS's familiar GReader-style article fields at the JSON root.
		$payload = $entry->toGReader();
		if (isset($payload['title']) && is_string($payload['title'])) {
			$payload['title'] = html_entity_decode($payload['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
		}
		$payload['ai_notifications'] = [
			'event' => $isUpdate ? 'article.updated' : 'article.publishable',
			'publishable' => $classification['score'] >= $threshold,
			'article_key' => hash(
				'sha256',
				(Minz_User::name() ?? '') . "\n" . $entry->feedId() . "\n" . $entry->guid()
			),
			'updated' => $isUpdate,
			'score' => $classification['score'],
			'threshold' => $threshold,
			'topics' => $this->stringList($classification['topics'] ?? []),
			'reason' => is_string($classification['reason'] ?? null) ? $classification['reason'] : '',
			'interest_matches' => $this->stringList($classification['interest_matches'] ?? []),
			'provider' => is_string($classification['provider'] ?? null) ? $classification['provider'] : '',
			'model' => is_string($classification['model'] ?? null) ? $classification['model'] : '',
		];

		$feedback = $this->feedbackPayload($entry);
		if ($feedback !== null) {
			$payload['feedback'] = $feedback;
		}

		$headers = [
			'Content-Type: application/json',
			'Accept: application/json',
		];

		$secret = trim($this->extension->getUserConfigurationString('webhook_secret') ?? '');
		if ($secret !== '') {
			$headers[] = 'X-FreshRSS-Pass: ' . $secret;
		}

		$response = FreshRSS_http_Util::httpGet(
			$url,
			null,
			'json',
			[],
			[
				CURLOPT_POST => true,
				CURLOPT_POSTFIELDS => json_encode(
					$payload,
					JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
				),
				CURLOPT_HTTPHEADER => $headers,
				CURLOPT_CONNECTTIMEOUT => 5,
				CURLOPT_TIMEOUT => 10,
			]
		);

		$status = is_numeric($response['status'] ?? null) ? (int)$response['status'] : 0;
		if (($response['fail'] ?? true) || $status < 200 || $status >= 300) {
			Minz_Log::warning('AI Notifications webhook request failed (HTTP ' . $status . ').');
		}
	}

	/** @return list<string> */
	private function stringList(mixed $value): array {
		if (!is_array($value)) {
			return [];
		}

		return array_values(array_filter($value, 'is_string'));
	}

	/** @return array{endpoint:string,method:string,actions:array<string,array<string,mixed>>}|null */
	private function feedbackPayload(FreshRSS_Entry $entry): ?array {
		$username = Minz_User::name() ?? '';
		$secret = $this->extension->getUserConfigurationString('ntfy_feedback_secret') ?? '';
		$feedId = $entry->feedId();
		$guid = $entry->guid();

		if ($username === '' || $secret === '' || $feedId <= 0 || $guid === '') {
			return null;
		}

		$entryId = $entry->id();
		$entryId = $entryId !== '' && $entryId !== '0' ? $entryId : null;

		$actions = [];
		foreach (['good', 'bad'] as $feedback) {
			$actions[$feedback] = [
				'user' => $username,
				'feed_id' => $feedId,
				'guid' => $guid,
				'entry_id' => $entryId,
				'feedback' => $feedback,
				'signature' => AINotificationsExtension::feedbackSignature(
					$username,
					$feedId,
					$guid,
					$entryId,
					$feedback,
					$secret
				),
			];
		}

		return [
			'endpoint' => Minz_Url::display('/api/misc.php?ext=AINotificationsFeedbackAPI', 'uri', true),
			'method' => 'POST',
			'actions' => $actions,
		];
	}
}