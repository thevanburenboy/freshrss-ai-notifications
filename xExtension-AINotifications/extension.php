<?php

declare(strict_types=1);

require_once __DIR__ . '/Services/Database.php';
require_once __DIR__ . '/Services/Classifier.php';

/**
 * FreshRSS AI Notifications.
 *
 * Version 0.1.0 implements the first milestone:
 * - Per-user OpenAI-compatible API settings and natural-language preferences.
 * - A lightweight queue populated during article import.
 * - Classification on the next FreshRSS user-maintenance pass.
 * - Optional, namespaced FreshRSS tags and persisted score/explanation.
 *
 * ntfy delivery and feedback-driven learning are intentionally scheduled for
 * later releases. No external worker or additional database is required.
 */
final class AINotificationsExtension extends Minz_Extension {
	private const DEFAULT_MODEL = 'gpt-4o-mini';
	private const DEFAULT_TIMEOUT = 45;
	private const DEFAULT_MAX_CONTENT_LENGTH = 6000;
	private const DEFAULT_BATCH_SIZE = 5;
	private const TAG_PREFIX = 'AI: ';

	#[\Override]
	public function init(): void {
		parent::init();

		$this->ensureDefaults();
		$this->registerHook(Minz_HookType::EntryBeforeAdd, $this->queueArticle(...), 10);
		$this->registerHook(Minz_HookType::FreshrssUserMaintenance, $this->processQueue(...));
	}

	#[\Override]
	public function install(): string|true {
		try {
			$db = new AINotificationsDatabase();
			return $db->installSchema() ? true : 'Could not create AI Notifications database tables. Check the FreshRSS log.';
		} catch (Throwable $e) {
			Minz_Log::error('AI Notifications install failed: ' . $e->getMessage());
			return 'Could not initialize AI Notifications storage: ' . $e->getMessage();
		}
	}

	#[\Override]
	public function handleConfigureAction(): void {
		if (Minz_Request::isPost()) {
			$apiUrl = trim(Minz_Request::paramString('api_url', plaintext: true));
			$apiUrl = preg_replace('#/chat/completions/?$#i', '', rtrim($apiUrl, '/')) ?? $apiUrl;
			$apiKey = trim(Minz_Request::paramString('api_key', plaintext: true));
			$model = trim(Minz_Request::paramString('model', plaintext: true));
			$interests = trim(Minz_Request::paramString('interests', plaintext: true));
			$avoid = trim(Minz_Request::paramString('avoid', plaintext: true));
			$threshold = max(0, min(10, Minz_Request::paramInt('threshold')));
			$maxContentLength = max(500, min(30000, Minz_Request::paramInt('max_content_length')));
			$batchSize = max(1, min(20, Minz_Request::paramInt('batch_size')));
			$timeout = max(5, min(180, Minz_Request::paramInt('timeout')));

			if ($apiUrl !== '' && !filter_var($apiUrl, FILTER_VALIDATE_URL)) {
				Minz_Request::bad('The API base URL must be a valid HTTP or HTTPS URL.', [
					'c' => 'extension', 'a' => 'configure', 'params' => ['e' => urlencode($this->getName())],
				]);
				return;
			}
			if ($apiUrl !== '' && !in_array(strtolower((string)parse_url($apiUrl, PHP_URL_SCHEME)), ['http', 'https'], true)) {
				Minz_Request::bad('The API URL must use HTTP or HTTPS.', [
					'c' => 'extension', 'a' => 'configure', 'params' => ['e' => urlencode($this->getName())],
				]);
				return;
			}

			$this->setUserConfigurationValue('api_url', $apiUrl);
			$this->setUserConfigurationValue('api_key', $apiKey);
			$this->setUserConfigurationValue('model', $model !== '' ? $model : self::DEFAULT_MODEL);
			$this->setUserConfigurationValue('interests', $interests);
			$this->setUserConfigurationValue('avoid', $avoid);
			$this->setUserConfigurationValue('threshold', $threshold);
			$this->setUserConfigurationValue('max_content_length', $maxContentLength);
			$this->setUserConfigurationValue('batch_size', $batchSize);
			$this->setUserConfigurationValue('timeout', $timeout);
			$this->setUserConfigurationValue('enable_tags', Minz_Request::paramBoolean('enable_tags'));

			Minz_Request::good('AI Notifications settings saved.', [
				'c' => 'extension', 'a' => 'configure', 'params' => ['e' => urlencode($this->getName())],
			]);
		}

		$this->ensureDefaults();
	}

	private function ensureDefaults(): void {
		$defaults = [
			'api_url' => '',
			'api_key' => '',
			'model' => self::DEFAULT_MODEL,
			'interests' => '',
			'avoid' => '',
			'threshold' => 8,
			'max_content_length' => self::DEFAULT_MAX_CONTENT_LENGTH,
			'batch_size' => self::DEFAULT_BATCH_SIZE,
			'timeout' => self::DEFAULT_TIMEOUT,
			'enable_tags' => true,
		];

		foreach ($defaults as $key => $value) {
			if ($this->getUserConfigurationValue($key) === null) {
				$this->setUserConfigurationValue($key, $value);
			}
		}
	}

	/** Queue only the small identifying fields; article content stays in FreshRSS. */
	public function queueArticle(FreshRSS_Entry $entry): FreshRSS_Entry {
		if (!$this->isReadyForClassification()) {
			return $entry;
		}

		$feedId = $entry->feedId();
		$guid = trim($entry->guid());
		if ($feedId <= 0 || $guid === '') {
			return $entry;
		}

		try {
			$db = new AINotificationsDatabase();
			$db->enqueue($feedId, $guid);
		} catch (Throwable $e) {
			Minz_Log::warning('AI Notifications could not queue article: ' . $e->getMessage());
		}
		return $entry;
	}

	/** Process jobs left by a previous import cycle for the current FreshRSS user. */
	public function processQueue(): void {
		if (!$this->isReadyForClassification()) {
			return;
		}

		try {
			$db = new AINotificationsDatabase();
			$jobs = $db->claimBatch($this->getUserConfigurationInt('batch_size') ?? self::DEFAULT_BATCH_SIZE);
			if ($jobs === []) {
				return;
			}
			$entryDao = FreshRSS_Factory::createEntryDao();
			$classifier = new AINotificationsClassifier($this);

			foreach ($jobs as $job) {
				try {
					$entry = $entryDao->searchByGuid((int)$job['feed_id'], (string)$job['guid']);
					if (!$entry instanceof FreshRSS_Entry) {
						$db->retry((int)$job['id'], (int)$job['attempts'], 'Article is not yet present in the main FreshRSS entry table.');
						continue;
					}

					$result = $classifier->classify($entry);
					if ($result === null) {
						$db->retry((int)$job['id'], (int)$job['attempts'], 'The AI endpoint returned an invalid response or could not be reached.');
						continue;
					}

					$this->applyClassification($entry, $result);
					if (!$entryDao->updateEntry($entry->toArray())) {
						$db->retry((int)$job['id'], (int)$job['attempts'], 'FreshRSS could not save the article classification.');
						continue;
					}

					$db->saveResult(
						$entry,
						$result,
						$this->getUserConfigurationString('model') ?? self::DEFAULT_MODEL,
						$this->getUserConfigurationInt('threshold') ?? 8
					);
					$db->complete((int)$job['id']);
				} catch (Throwable $e) {
					$db->retry((int)$job['id'], (int)$job['attempts'], $e->getMessage());
				}
			}
		} catch (Throwable $e) {
			Minz_Log::error('AI Notifications queue worker failed: ' . $e->getMessage());
		}
	}

	private function isReadyForClassification(): bool {
		return trim($this->getUserConfigurationString('api_url') ?? '') !== '' &&
			trim($this->getUserConfigurationString('interests') ?? '') !== '';
	}

	/** @param array{score:int,topics:list<string>,reason:string,interest_matches:list<string>} $result */
	private function applyClassification(FreshRSS_Entry $entry, array $result): void {
		$entry->_attribute($this->getEntrypoint(), [
			'score' => $result['score'],
			'topics' => $result['topics'],
			'reason' => $result['reason'],
			'classified_at' => date(DATE_ATOM),
		]);

		if (!($this->getUserConfigurationBool('enable_tags') ?? true)) {
			return;
		}

		// AI: is a reserved namespace. All existing non-AI tags are preserved.
		$tags = array_values(array_filter(
			$entry->tags(),
			static fn(string $tag): bool => !str_starts_with(htmlspecialchars_decode($tag, ENT_QUOTES), self::TAG_PREFIX)
		));
		foreach ($result['topics'] as $topic) {
			$topic = trim($topic);
			if ($topic !== '') {
				$tags[] = htmlspecialchars(self::TAG_PREFIX . $topic, ENT_COMPAT, 'UTF-8');
			}
		}
		$threshold = $this->getUserConfigurationInt('threshold') ?? 8;
		if ($result['score'] >= $threshold) {
			$tags[] = self::TAG_PREFIX . 'Notify';
		}
		$entry->_tags(array_values(array_unique($tags)));
	}
}
