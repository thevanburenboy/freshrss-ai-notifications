<?php

declare(strict_types=1);

require_once __DIR__ . '/../xExtension-AINotifications/extension.php';

/** Signed, no-session API endpoint for ntfy feedback action buttons. */
final class AINotificationsFeedbackAPIExtension extends Minz_Extension {
	private const SOURCE_EXTENSION_NAME = 'AI Notifications';
	private const MAX_REQUEST_BYTES = 16384;

	#[\Override]
	public function init(): void {
		parent::init();
		$this->registerHook(Minz_HookType::ApiMisc, $this->handleApiRequest(...));
	}

	public function handleApiRequest(): void {
		$this->setCorsHeaders();
		$method = strtoupper(is_string($_SERVER['REQUEST_METHOD'] ?? null) ? $_SERVER['REQUEST_METHOD'] : 'GET');
		if ($method === 'OPTIONS') {
			http_response_code(204);
			return;
		}
		if ($method !== 'POST') {
			header('Allow: POST, OPTIONS');
			$this->respond(405, ['ok' => false, 'error' => 'Method not allowed.']);
			return;
		}

		$raw = file_get_contents('php://input', false, null, 0, self::MAX_REQUEST_BYTES + 1);
		if (!is_string($raw) || strlen($raw) > self::MAX_REQUEST_BYTES) {
			$this->respond(413, ['ok' => false, 'error' => 'Request too large.']);
			return;
		}
		try {
			$request = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			$this->respond(400, ['ok' => false, 'error' => 'Invalid JSON.']);
			return;
		}
		if (!is_array($request)) {
			$this->respond(400, ['ok' => false, 'error' => 'Invalid request.']);
			return;
		}

		$username = $request['user'] ?? null;
		$feedId = filter_var($request['feed_id'] ?? null, FILTER_VALIDATE_INT);
		$guid = $request['guid'] ?? null;
		$entryId = $request['entry_id'] ?? null;
		$feedback = $request['feedback'] ?? null;
		$signature = $request['signature'] ?? null;
		if (
			!is_string($username) || $username === '' ||
			$feedId === false || $feedId <= 0 ||
			!is_string($guid) || $guid === '' || strlen($guid) > 8192 ||
			(!is_string($entryId) && $entryId !== null) ||
			!in_array($feedback, ['good', 'bad'], true) ||
			!is_string($signature) || preg_match('/^[a-f0-9]{64}$/D', $signature) !== 1
		) {
			$this->respond(400, ['ok' => false, 'error' => 'Invalid request.']);
			return;
		}
		if ($entryId === '') {
			$entryId = null;
		}

		$notification = null;
		if (array_key_exists('notification', $request)) {
			$notification = $this->parseNotification($request['notification']);
			if ($notification === null) {
				$this->respond(400, ['ok' => false, 'error' => 'Invalid notification data.']);
				return;
			}
		}

		if (!FreshRSS_user_Controller::checkUsername($username)) {
			$this->respond(403, ['ok' => false, 'error' => 'Invalid feedback signature.']);
			return;
		}
		try {
			FreshRSS_Context::initUser($username);
			if (!FreshRSS_Context::hasUserConf() || !FreshRSS_Context::userConf()->enabled) {
				$this->respond(403, ['ok' => false, 'error' => 'Invalid feedback signature.']);
				return;
			}

			$userConf = FreshRSS_Context::userConf();
			$enabledExtensions = $userConf->extensions_enabled;
			$extensionConfigs = $userConf->extensions;
			$settingsValue = is_array($extensionConfigs)
				? ($extensionConfigs[self::SOURCE_EXTENSION_NAME] ?? null)
				: null;
			$legacySettings = is_array($settingsValue) ? $settingsValue : [];

			if (!is_array($enabledExtensions) || empty($enabledExtensions[self::SOURCE_EXTENSION_NAME])) {
				$this->respond(403, ['ok' => false, 'error' => 'Invalid feedback signature.']);
				return;
			}

			try {
				$settingsDb = new AINotificationsDatabase();
				$settingsDb->initializeSettings(
					$legacySettings,
					AINotificationsExtension::settingsDefaults()
				);
				$settings = $settingsDb->getSettings();
				$secret = $settingsDb->getSettingString('ntfy_feedback_secret') ?? '';
			} catch (Throwable $e) {
				Minz_Log::warning('AI Notifications feedback API could not load settings.');
				$this->respond(500, ['ok' => false, 'error' => 'Could not load feedback settings.']);
				return;
			}

			if ($secret === '') {
				$this->respond(403, ['ok' => false, 'error' => 'Invalid feedback signature.']);
				return;
			}

			$expectedSignature = AINotificationsExtension::feedbackSignature(
				$username,
				$feedId,
				$guid,
				$entryId,
				$feedback,
				$secret,
				$notification
			);
			if (!hash_equals($expectedSignature, $signature)) {
				$this->respond(403, ['ok' => false, 'error' => 'Invalid feedback signature.']);
				return;
			}

			$settingsDb->saveFeedback(
				$feedId,
				$guid,
				$entryId,
				$feedback
			);
			if ($notification !== null) {
				$this->removeNotificationActions($settings, $notification);
			}
			$this->respond(200, ['ok' => true]);
		} catch (Throwable) {
			Minz_Log::warning('AI Notifications feedback API request failed.');
			$this->respond(500, ['ok' => false, 'error' => 'Could not save feedback.']);
		}
	}

	/** @return array{server_url:string,topic:string,sequence_id:string,message:string,title:string,click:string,icon:string}|null */
	private function parseNotification(mixed $value): ?array {
		if (!is_array($value)) {
			return null;
		}
		$serverUrl = $value['server_url'] ?? null;
		$topic = $value['topic'] ?? null;
		$sequenceId = $value['sequence_id'] ?? null;
		$message = $value['message'] ?? null;
		$title = $value['title'] ?? null;
		$click = $value['click'] ?? null;
		$icon = $value['icon'] ?? null;
		if (
			!is_string($serverUrl) || strlen($serverUrl) > 2048 || !$this->validServerUrl($serverUrl) ||
			!is_string($topic) || preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $topic) !== 1 ||
			!is_string($sequenceId) || preg_match('/^[a-f0-9]{32}$/D', $sequenceId) !== 1 ||
			!is_string($message) || strlen($message) > 4000 ||
			!is_string($title) || strlen($title) > 1024 ||
			!is_string($click) || strlen($click) > 4096 ||
			!is_string($icon) || strlen($icon) > 4096
		) {
			return null;
		}
		return [
			'server_url' => rtrim($serverUrl, '/'),
			'topic' => $topic,
			'sequence_id' => $sequenceId,
			'message' => $message,
			'title' => $title,
			'click' => $click,
			'icon' => $icon,
		];
	}

	/** @param array<string,mixed>|null $settings
	 *  @param array{server_url:string,topic:string,sequence_id:string,message:string,title:string,click:string,icon:string} $notification
	 */
	private function removeNotificationActions(?array $settings, array $notification): void {
		$serverUrl = $notification['server_url'];
		$topic = $notification['topic'];
		if (!$this->validServerUrl($serverUrl)) {
			return;
		}

		$payload = [
			'topic' => $topic,
			'sequence_id' => $notification['sequence_id'],
			'message' => $notification['message'],
			'title' => $notification['title'],
			'actions' => [],
		];
		if ($notification['click'] !== '') {
			$payload['click'] = $notification['click'];
		}
		if ($notification['icon'] !== '') {
			$payload['icon'] = $notification['icon'];
		}

		$headers = ['Content-Type: application/json', 'Accept: application/json'];
		$token = is_array($settings) && is_string($settings['ntfy_token'] ?? null)
			? trim($settings['ntfy_token'])
			: '';
		if ($token !== '') {
			$headers[] = 'Authorization: Bearer ' . $token;
		}
		try {
			$response = FreshRSS_http_Util::httpGet(
				$serverUrl,
				null,
				'json',
				[],
				[
					CURLOPT_POST => true,
					CURLOPT_POSTFIELDS => json_encode(
						$payload,
						JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
					),
					CURLOPT_HTTPHEADER => $headers,
					CURLOPT_CONNECTTIMEOUT => 3,
					CURLOPT_TIMEOUT => 5,
				]
			);
			$status = is_numeric($response['status'] ?? null) ? (int)$response['status'] : 0;
			if (($response['fail'] ?? true) || $status < 200 || $status >= 300) {
				Minz_Log::warning('AI Notifications could not remove ntfy feedback actions (HTTP ' . $status . ').');
			}
		} catch (Throwable) {
			Minz_Log::warning('AI Notifications could not remove ntfy feedback actions.');
		}
	}

	private function validServerUrl(string $url): bool {
		$parts = parse_url($url);
		return is_array($parts) &&
			in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true) &&
			isset($parts['host']) &&
			!isset($parts['user']) && !isset($parts['pass']) &&
			!isset($parts['query']) && !isset($parts['fragment']);
	}

	private function setCorsHeaders(): void {
		header('Access-Control-Allow-Origin: *');
		header('Access-Control-Allow-Methods: POST, OPTIONS');
		header('Access-Control-Allow-Headers: Content-Type');
		header('Access-Control-Max-Age: 600');
		header('Cache-Control: no-store');
		header('Content-Type: application/json; charset=UTF-8');
		header('X-Content-Type-Options: nosniff');
	}

	/** @param array<string,mixed> $payload */
	private function respond(int $status, array $payload): void {
		http_response_code($status);
		echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
	}
}
